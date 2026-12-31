<?php

use App\Actions\Emails\BuildTrackedEmailHtml;
use App\Actions\Emails\FinalizeEmailSend;
use App\Actions\Emails\FinalizeEmailSendIfSettled;
use App\Actions\Emails\FinishEmailSendLoading;
use App\Actions\Emails\RetryEmailDeliveries;
use App\Actions\Emails\StopEmailSend;
use App\Enums\EmailDeliveryStatus;
use App\Enums\EmailStatus;
use App\Exceptions\EmailTransportException;
use App\Jobs\PrepareEmailSendChunk;
use App\Jobs\SendEmailDelivery;
use App\Models\Email;
use App\Models\EmailDelivery;
use App\Models\EmailSendRun;
use App\Models\TeamEmailIntegration;
use App\Services\TeamMailer;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/**
 * A campaign mid-send with one open send run.
 *
 * @param  array<string, mixed>  $attributes
 */
function sendingCampaign(array $attributes = []): Email
{
    $email = Email::factory()->create([
        'html' => '<p>Hello</p>',
        'status' => EmailStatus::Sending,
        'recipient_count' => 2,
        'send_started_at' => now()->subMinute(),
        'recipients_loaded_at' => now(),
        ...$attributes,
    ]);
    TeamEmailIntegration::factory()->for($email->team)->ses()->create();
    EmailSendRun::factory()->for($email)->create(['recipient_count' => $email->recipient_count]);

    return $email;
}

test('the last delivery to settle closes the send once its recipients are loaded', function () {
    Mail::fake();
    $email = sendingCampaign();
    EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Sent, 'sent_at' => now()]);
    $last = EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Queued]);

    app()->call([new SendEmailDelivery($last->id), 'handle']);

    expect($last->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and($email->fresh()->status)->toBe(EmailStatus::Sent)
        ->and($email->fresh()->sent_at)->not->toBeNull()
        ->and($email->sendRuns()->sole()->finished_at)->not->toBeNull();
});

test('a send still loading recipients stays open when its deliveries settle', function () {
    Mail::fake();
    $email = sendingCampaign(['recipients_loaded_at' => null, 'recipient_count' => 1]);
    $delivery = EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Queued]);

    app()->call([new SendEmailDelivery($delivery->id), 'handle']);

    expect($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and($email->fresh()->status)->toBe(EmailStatus::Sending)
        ->and($email->fresh()->sent_at)->toBeNull()
        ->and($email->sendRuns()->sole()->finished_at)->toBeNull();
});

test('the end of loading closes the send only when no delivery is in flight', function (
    EmailDeliveryStatus $deliveryStatus,
    EmailStatus $expectedStatus,
) {
    $email = sendingCampaign(['recipients_loaded_at' => null, 'recipient_count' => 1, 'batch_id' => 'loader-batch']);
    EmailDelivery::factory()->for($email)->create(['status' => $deliveryStatus]);
    [, $batch] = (new PrepareEmailSendChunk($email->id))->withFakeBatch('loader-batch');

    (new FinishEmailSendLoading($email->id))($batch);

    expect($email->fresh()->recipients_loaded_at)->not->toBeNull()
        ->and($email->fresh()->status)->toBe($expectedStatus);
})->with([
    'every delivery settled' => [EmailDeliveryStatus::Sent, EmailStatus::Sent],
    'a delivery still queued' => [EmailDeliveryStatus::Queued, EmailStatus::Sending],
    'a delivery mid-handoff' => [EmailDeliveryStatus::Sending, EmailStatus::Sending],
]);

test('a stopped send closes once nothing handed to the transport is outstanding', function (
    EmailDeliveryStatus $leftoverStatus,
    bool $closes,
    EmailDeliveryStatus $expectedLeftoverStatus,
) {
    $email = sendingCampaign(['status' => EmailStatus::Stopped]);
    EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Sent]);
    $leftover = EmailDelivery::factory()->for($email)->create([
        'status' => $leftoverStatus,
        'send_attempted_at' => $leftoverStatus === EmailDeliveryStatus::Sending ? now() : null,
    ]);

    $finalized = app(FinalizeEmailSendIfSettled::class)->handle($email->id);

    expect($finalized)->toBe($closes)
        ->and($email->sendRuns()->sole()->finished_at !== null)->toBe($closes)
        ->and($leftover->fresh()->status)->toBe($expectedLeftoverStatus)
        ->and($email->fresh()->status)->toBe(EmailStatus::Stopped);
})->with([
    // A loader that read the campaign just before the stop can insert rows
    // that no job can claim any more; they must not hold the send open.
    'a queued row no job can claim' => [EmailDeliveryStatus::Queued, true, EmailDeliveryStatus::Cancelled],
    'a delivery still mid-handoff' => [EmailDeliveryStatus::Sending, false, EmailDeliveryStatus::Sending],
]);

test('a closed send is not finalized again by a late job', function () {
    $email = sendingCampaign(['recipient_count' => 1]);
    EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Sent]);
    $finalizer = app(FinalizeEmailSendIfSettled::class);
    $finalizer->handle($email->id);
    $sentAt = $email->fresh()->sent_at;
    $this->travel(5)->minutes();

    $finalizedAgain = $finalizer->handle($email->id);

    expect($finalizedAgain)->toBeFalse()
        ->and($email->fresh()->sent_at)->toEqual($sentAt);
});

test('a delivery that fails for good closes the send when it was the last one', function () {
    $email = sendingCampaign();
    EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Sent]);
    $last = EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Queued]);

    (new SendEmailDelivery($last->id))->failed(new EmailTransportException);

    expect($last->fresh()->status)->toBe(EmailDeliveryStatus::Failed)
        ->and($email->fresh()->status)->toBe(EmailStatus::PartiallyFailed)
        ->and($email->sendRuns()->sole()->finished_at)->not->toBeNull();
});

test('a batch dispatched before sends left the batch does not fail recipients still waiting', function () {
    $email = sendingCampaign(['recipients_loaded_at' => null, 'batch_id' => 'legacy-batch']);
    EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Sent]);
    [, $batch] = (new PrepareEmailSendChunk($email->id))->withFakeBatch('legacy-batch');
    $waiting = EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Queued]);

    (new FinalizeEmailSend($email->id))($batch);

    expect($waiting->fresh()->status)->toBe(EmailDeliveryStatus::Queued)
        ->and($email->fresh()->status)->toBe(EmailStatus::Sending)
        ->and($email->fresh()->recipients_loaded_at)->not->toBeNull();
});

test('stopping a fully loaded send with nothing in flight closes it at once', function () {
    $email = sendingCampaign();
    EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Sent]);
    $waiting = EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Queued]);

    app(StopEmailSend::class)->handle($email);

    expect($waiting->fresh()->status)->toBe(EmailDeliveryStatus::Cancelled)
        ->and($email->fresh()->status)->toBe(EmailStatus::Stopped)
        ->and($email->sendRuns()->sole()->finished_at)->not->toBeNull();
});

test('a retry queues its deliveries without a batch and closes the send when they finish', function () {
    Mail::fake();
    Queue::fake([SendEmailDelivery::class]);
    $email = Email::factory()->create([
        'html' => '<p>Hello</p>',
        'status' => EmailStatus::PartiallyFailed,
        'recipient_count' => 2,
        'send_started_at' => now()->subHour(),
        'sent_at' => now()->subHour(),
        'batch_id' => 'the-first-send-batch',
    ]);
    TeamEmailIntegration::factory()->for($email->team)->ses()->create();
    EmailSendRun::factory()->for($email)->finished()->create(['recipient_count' => 2]);
    EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Sent]);
    $failed = EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Failed]);

    app(RetryEmailDeliveries::class)->handle($email);

    Queue::assertPushedOn('campaigns', SendEmailDelivery::class);
    Queue::assertPushed(SendEmailDelivery::class, 1);
    expect($email->fresh()->batch_id)->toBeNull()
        ->and($email->fresh()->status)->toBe(EmailStatus::Sending);

    Queue::pushed(SendEmailDelivery::class)->each(fn (SendEmailDelivery $job) => app()->call([$job, 'handle']));

    expect($failed->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and($email->fresh()->status)->toBe(EmailStatus::Sent)
        ->and($email->sendRuns()->whereNull('finished_at')->exists())->toBeFalse();
});

test('a delivery the provider never confirmed closes the send when it was the last one', function () {
    $email = sendingCampaign();
    EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Sent]);
    $last = EmailDelivery::factory()->for($email)->create(['status' => EmailDeliveryStatus::Queued]);
    $teamMailer = Mockery::mock(TeamMailer::class);
    $teamMailer->shouldReceive('resolve')->andReturn(app(TeamMailer::class)->resolve($email->team));
    $teamMailer->shouldReceive('sendResolved')->once()->andThrow(unconfirmedSmtpHandover());

    (new SendEmailDelivery($last->id))->handle(app(BuildTrackedEmailHtml::class), $teamMailer);

    expect($last->fresh()->isUnconfirmed())->toBeTrue()
        ->and($email->fresh()->status)->toBe(EmailStatus::PartiallyFailed);
});

test('the rerun of a job whose worker died after its last delivery settled closes the send', function () {
    $email = sendingCampaign(['recipient_count' => 1]);
    $delivery = EmailDelivery::factory()->for($email)->create([
        'status' => EmailDeliveryStatus::Sent,
        'send_attempted_at' => now(),
    ]);

    // The sync queue runs the middleware, which drops a job with nothing to claim.
    SendEmailDelivery::dispatch($delivery->id);

    expect($email->fresh()->status)->toBe(EmailStatus::Sent)
        ->and($email->sendRuns()->sole()->finished_at)->not->toBeNull();
});

test('the sweep closes the run of a stopped send whose last handover never reported back', function () {
    $email = sendingCampaign(['status' => EmailStatus::Stopped, 'recipient_count' => 1]);
    $stuck = EmailDelivery::factory()->for($email)->create([
        'status' => EmailDeliveryStatus::Sending,
        'send_attempted_at' => now()->subDay(),
    ]);

    $this->artisan('emails:resume')->assertSuccessful();

    expect($stuck->fresh()->status)->toBe(EmailDeliveryStatus::Failed)
        ->and($email->fresh()->status)->toBe(EmailStatus::Stopped)
        ->and($email->sendRuns()->sole()->finished_at)->not->toBeNull();
});
