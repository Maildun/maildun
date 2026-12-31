<?php

namespace App\Jobs;

use App\Actions\Emails\BuildTrackedEmailHtml;
use App\Actions\Emails\FinalizeEmailSendIfSettled;
use App\Actions\Emails\RecordEmailAddressHealth;
use App\Actions\Emails\RenderCampaignContent;
use App\Concerns\ThrottlesEmailDelivery;
use App\Enums\EmailDeliveryStatus;
use App\Enums\EmailFailureCode;
use App\Enums\EmailProvider;
use App\Enums\EmailStatus;
use App\Exceptions\EmailAddressSuppressedException;
use App\Exceptions\EmailTransportException;
use App\Mail\CampaignEmail;
use App\Models\Email;
use App\Models\EmailDelivery;
use App\Models\EmailDeliveryAttempt;
use App\Models\Subscriber;
use App\Services\ResolvedEmailTransport;
use App\Services\TeamMailer;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\Skip;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendEmailDelivery implements ShouldQueue
{
    /**
     * Send jobs are no longer added to the campaign batch. Batchable stays so
     * jobs queued inside a batch before that change still report to it.
     */
    use Batchable, Queueable, ThrottlesEmailDelivery;

    public int $tries = 3;

    public int $timeout = 45;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    public function __construct(public int $deliveryId)
    {
        $this->onQueue(config('delivery.queues.campaigns'));
    }

    /**
     * Execute the job.
     *
     * Every outcome that settles the row (sent, unconfirmed, rejected,
     * cancelled, or a claim another attempt already holds) then asks whether
     * the campaign is done: send jobs are not counted by a batch, so the last
     * one closes it. A transport error that returns the row to the queue
     * throws instead, and asks nothing.
     */
    public function handle(
        BuildTrackedEmailHtml $trackedHtml,
        TeamMailer $teamMailer,
        ?RenderCampaignContent $renderer = null,
    ): void {
        $emailId = $this->deliver($trackedHtml, $teamMailer, $renderer ?? new RenderCampaignContent);

        app(FinalizeEmailSendIfSettled::class)->handle($emailId);
    }

    /**
     * Send the delivery unless it was suppressed or another attempt owns it.
     *
     * @return int The campaign the delivery belongs to.
     */
    private function deliver(
        BuildTrackedEmailHtml $trackedHtml,
        TeamMailer $teamMailer,
        RenderCampaignContent $renderer,
    ): int {
        $delivery = EmailDelivery::query()->with([
            'email.team',
            'email.audience',
            'email.links',
            'email.attachments',
        ])->findOrFail($this->deliveryId);

        if (app(RecordEmailAddressHealth::class)->isSuppressed(
            $delivery->email->team,
            $delivery->email_address,
        )) {
            EmailDelivery::query()
                ->whereKey($delivery->id)
                ->where('status', EmailDeliveryStatus::Queued)
                ->update([
                    'status' => EmailDeliveryStatus::Rejected,
                    'failure_reason' => __(EmailAddressSuppressedException::MESSAGE),
                    'failure_code' => EmailFailureCode::AddressSuppressed,
                ]);

            return $delivery->email_id;
        }

        $html = $trackedHtml->build($delivery);
        $mergeData = $delivery->merge_data ?? [];
        $subject = $renderer->text($delivery->email->subject, $mergeData);
        // Links last so no snapshotted custom field can shadow the opt-out.
        $plainText = $renderer->plainText($delivery->email, [...$mergeData, ...$trackedHtml->linkData($delivery)]);

        /** @var array{ResolvedEmailTransport, EmailDeliveryAttempt}|null $claimedAttempt */
        $claimedAttempt = DB::transaction(function () use ($delivery, $teamMailer): ?array {
            if (! $this->claim($delivery)) {
                return null;
            }

            $transport = $teamMailer->resolve($delivery->email->team);
            $attempt = $delivery->attempts()->create([
                'team_email_integration_id' => $transport->integrationId,
                'integration_uuid' => $transport->integrationUuid,
                'integration_name' => $transport->integrationName,
                'provider' => $transport->provider,
                'status' => EmailDeliveryStatus::Sending,
                'ses_configuration_set' => $transport->sesConfigurationSet,
                'ses_sns_topic_arn_hash' => $transport->sesSnsTopicArnHash,
                'send_attempted_at' => now(),
            ]);

            $delivery->forceFill([
                'provider' => $transport->provider->value,
                'uses_team_email_integration' => true,
            ])->save();

            return [$transport, $attempt];
        }, attempts: 3);

        if ($claimedAttempt === null) {
            return $delivery->email_id;
        }

        $this->markCampaignSending($delivery);

        [$transport, $attempt] = $claimedAttempt;

        try {
            $sentMessage = $teamMailer->sendResolved(
                $transport,
                $delivery->email_address,
                new CampaignEmail($delivery, $html, $attempt, $subject, $plainText),
                $delivery->email->resolvedFromAddress(),
            );
        } catch (Throwable $exception) {
            // The message may already be with the provider: keep the claim and
            // do not retry. Late feedback or a deliberate retry can still
            // change the row, as with any delivery that never reported back.
            if ($exception instanceof EmailTransportException && $exception->outcomeIsUnknown()) {
                $this->closeUnconfirmed($attempt, $delivery);

                return $delivery->email_id;
            }

            $this->failAttempt($attempt, $exception);
            $this->releaseClaim($delivery);

            // The provider will refuse it again, so do not spend the retries.
            if ($exception instanceof EmailTransportException && $exception->permanent) {
                $this->fail($exception);

                return $delivery->email_id;
            }

            throw $exception;
        }

        $sentAt = now();
        $providerMessageId = TeamMailer::providerMessageId($sentMessage);

        // One write per row. Feedback can land while the transport is still
        // returning, so the status only advances from Sending and never
        // overwrites a Delivered or Bounced outcome that is already stored.
        DB::transaction(function () use ($attempt, $delivery, $providerMessageId, $sentAt): void {
            EmailDeliveryAttempt::query()
                ->whereKey($attempt->id)
                ->update([
                    'provider_message_id' => $providerMessageId,
                    'sent_at' => $sentAt,
                    'status' => $this->sentUnlessSettled(),
                ]);

            EmailDelivery::query()
                ->whereKey($delivery->id)
                ->update([
                    'provider_message_id' => $providerMessageId,
                    'sent_at' => $sentAt,
                    'status' => $this->sentUnlessSettled(),
                ]);
        }, attempts: 3);

        return $delivery->email_id;
    }

    public function failed(?Throwable $exception): void
    {
        $this->recordFailure($exception);
        $this->closeSettledCampaign();
    }

    private function recordFailure(?Throwable $exception): void
    {
        $failureReason = $exception instanceof EmailTransportException
            ? $exception->getMessage()
            : __('Delivery failed.');
        $failureCode = $exception instanceof EmailTransportException
            ? $exception->failureCode
            : EmailFailureCode::Unknown;

        $failed = DB::transaction(function () use ($failureReason, $failureCode): int {
            EmailDeliveryAttempt::query()
                ->where('email_delivery_id', $this->deliveryId)
                ->where('status', EmailDeliveryStatus::Sending)
                ->update([
                    'status' => EmailDeliveryStatus::Failed,
                    'failure_reason' => $failureReason,
                ]);

            return EmailDelivery::query()
                ->whereKey($this->deliveryId)
                ->whereIn('status', [EmailDeliveryStatus::Queued, EmailDeliveryStatus::Sending])
                ->update([
                    'status' => EmailDeliveryStatus::Failed,
                    'failure_reason' => $failureReason,
                    'failure_code' => $failureCode,
                ]);
        }, attempts: 3);

        // A late failure must not count against the address's health when the
        // delivery had already finished, and neither does a failure that says
        // nothing about the address: a timeout, or a workspace-side problem
        // such as a disconnected provider or an unverified sender.
        if ($failed === 0
            || ! $exception instanceof EmailTransportException
            || $exception->failureCode !== EmailFailureCode::ProviderRefused) {
            return;
        }

        $delivery = EmailDelivery::query()->with('email.team')->find($this->deliveryId);
        $provider = $delivery === null ? null : EmailProvider::tryFrom($delivery->provider);

        if ($delivery !== null && $provider !== null) {
            app(RecordEmailAddressHealth::class)->recordFailure(
                $delivery->email->team,
                $delivery->email_address,
                $provider,
                $failureReason,
            );
        }
    }

    /** @return list<string> */
    public function tags(): array
    {
        return ['delivery:'.$this->deliveryId, 'campaign-delivery'];
    }

    /**
     * A stopped campaign can leave hundreds of thousands of these jobs queued.
     * Each would take a send slot and then find nothing to claim, starving
     * every other send for hours, so drop them before the throttle: a job
     * from a cancelled batch, or one whose delivery can no longer be claimed.
     *
     * @return list<object>
     */
    protected function middlewareBeforeSendSlot(): array
    {
        return [
            new SkipIfBatchCancelled,
            Skip::unless(fn (): bool => $this->canStillSend()),
        ];
    }

    /**
     * A job that finds nothing to claim is dropped without reaching handle().
     * It may be the rerun of a job whose worker died after settling the last
     * delivery, so it still asks whether the campaign is done.
     */
    private function canStillSend(): bool
    {
        if ($this->claimableDelivery()->exists()) {
            return true;
        }

        $this->closeSettledCampaign();

        return false;
    }

    private function closeSettledCampaign(): void
    {
        $emailId = EmailDelivery::query()->whereKey($this->deliveryId)->value('email_id');

        if ($emailId !== null) {
            app(FinalizeEmailSendIfSettled::class)->handle((int) $emailId);
        }
    }

    /**
     * Fail a handover the provider never confirmed, the way FinalizeEmailSend
     * fails one that never reported back. send_attempted_at stays set, which
     * marks the delivery as unconfirmed so a retry asks first.
     */
    private function closeUnconfirmed(EmailDeliveryAttempt $attempt, EmailDelivery $delivery): void
    {
        $failureReason = __('The email provider did not confirm whether it accepted this email.');

        DB::transaction(function () use ($attempt, $delivery, $failureReason): void {
            EmailDeliveryAttempt::query()
                ->whereKey($attempt->id)
                ->where('status', EmailDeliveryStatus::Sending)
                ->update([
                    'status' => EmailDeliveryStatus::Failed,
                    'failure_reason' => $failureReason,
                ]);

            EmailDelivery::query()
                ->whereKey($delivery->id)
                ->where('status', EmailDeliveryStatus::Sending)
                ->update([
                    'status' => EmailDeliveryStatus::Failed,
                    'failure_reason' => $failureReason,
                    'failure_code' => EmailFailureCode::NoReport,
                ]);
        }, attempts: 3);
    }

    /**
     * Moves a row from Sending to Sent and leaves any other status alone.
     * Both values are enum constants, never input.
     */
    private function sentUnlessSettled(): Expression
    {
        return DB::raw(sprintf(
            "CASE WHEN status = '%s' THEN '%s' ELSE status END",
            EmailDeliveryStatus::Sending->value,
            EmailDeliveryStatus::Sent->value,
        ));
    }

    /**
     * The delivery, while it is still waiting for its first claim and its
     * campaign is still sending.
     *
     * @return Builder<EmailDelivery>
     */
    private function claimableDelivery(): Builder
    {
        return EmailDelivery::query()
            ->whereKey($this->deliveryId)
            ->where('status', EmailDeliveryStatus::Queued)
            ->whereNull('send_attempted_at')
            ->whereIn('email_id', Email::query()->whereIn('status', EmailStatus::active())->select('id'));
    }

    /**
     * Take ownership of the delivery immediately before handing it to the mail
     * transport. Only one attempt can win, so a retry that lands here after the
     * transport already accepted the message stops instead of sending again.
     */
    private function claim(EmailDelivery $delivery): bool
    {
        // The campaign must still be sending. StopEmailSend flips the campaign
        // and cancels unclaimed rows in one transaction, so a racing claim
        // either wins (and sends) or sees the stop (and sends nothing). The
        // recipient must also still be opted in: an unsubscribe or a deleted
        // membership after the row was queued means nobody is mailed.
        $claimed = $this->claimableDelivery()
            ->whereExists($this->optedInRecipient())
            ->update([
                'status' => EmailDeliveryStatus::Sending,
                'send_attempted_at' => now(),
                'failure_reason' => null,
                'failure_code' => null,
            ]) === 1;

        if (! $claimed) {
            $this->cancelForUnavailableRecipient($delivery);
        }

        return $claimed;
    }

    /**
     * Close a still-queued row whose recipient unsubscribed or was removed, so
     * FinalizeEmailSend does not report it as a send that never came back.
     */
    private function cancelForUnavailableRecipient(EmailDelivery $delivery): void
    {
        EmailDelivery::query()
            ->whereKey($delivery->id)
            ->where('status', EmailDeliveryStatus::Queued)
            ->whereNull('send_attempted_at')
            ->whereNotExists($this->optedInRecipient())
            ->update([
                'status' => EmailDeliveryStatus::Cancelled,
                'failure_reason' => __('The recipient unsubscribed or was removed before this email was sent.'),
                'failure_code' => EmailFailureCode::RecipientUnavailable,
            ]);
    }

    /**
     * The delivery's subscriber, provided they still exist and are opted in.
     *
     * @return Builder<Subscriber>
     */
    private function optedInRecipient(): Builder
    {
        return Subscriber::query()
            ->optedIn()
            ->whereColumn('subscribers.id', 'email_deliveries.subscriber_id');
    }

    /**
     * Move a queued campaign to Sending once a delivery wins its claim. The
     * write is conditional so a late or duplicate job, which loses the claim
     * or lands after FinalizeEmailSend, never reopens a finished campaign.
     */
    private function markCampaignSending(EmailDelivery $delivery): void
    {
        if ($delivery->email->status !== EmailStatus::Queued) {
            return;
        }

        Email::query()
            ->whereKey($delivery->email_id)
            ->where('status', EmailStatus::Queued)
            ->update(['status' => EmailStatus::Sending]);
    }

    /**
     * Hand the delivery back when the transport refused it. Nothing reached the
     * recipient, so the queue is free to try again on the usual backoff.
     */
    private function releaseClaim(EmailDelivery $delivery): void
    {
        EmailDelivery::query()
            ->whereKey($delivery->id)
            ->where('status', EmailDeliveryStatus::Sending)
            ->update([
                'status' => EmailDeliveryStatus::Queued,
                'send_attempted_at' => null,
            ]);
    }

    private function failAttempt(EmailDeliveryAttempt $attempt, Throwable $exception): void
    {
        $failureReason = $exception instanceof EmailTransportException
            ? $exception->getMessage()
            : __('Delivery failed.');

        EmailDeliveryAttempt::query()
            ->whereKey($attempt->id)
            ->where('status', EmailDeliveryStatus::Sending)
            ->update([
                'status' => EmailDeliveryStatus::Failed,
                'failure_reason' => $failureReason,
            ]);
    }
}
