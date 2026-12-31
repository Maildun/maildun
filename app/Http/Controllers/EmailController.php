<?php

namespace App\Http\Controllers;

use App\Actions\Emails\BuildCampaignInsights;
use App\Actions\Emails\BuildSendReadiness;
use App\Actions\Emails\BuildTrackedEmailHtml;
use App\Actions\Emails\DuplicateEmail;
use App\Actions\Emails\LintCampaignContent;
use App\Actions\Emails\QueueCampaignTestEmail;
use App\Actions\Emails\QueueRemainingRecipients;
use App\Actions\Emails\RecordEmailAddressHealth;
use App\Actions\Emails\RenderCampaignContent;
use App\Actions\Emails\RetryEmailDeliveries;
use App\Actions\Emails\ScheduleEmailSend;
use App\Actions\Emails\StartEmailSend;
use App\Actions\Emails\StopEmailSend;
use App\Actions\Media\BuildMediaLibrary;
use App\Concerns\FiltersCampaignRecipients;
use App\Concerns\SearchesText;
use App\Enums\AudienceAttributeType;
use App\Enums\EmailAddressHealthReason;
use App\Enums\EmailDeliveryStatus;
use App\Enums\EmailEditor;
use App\Enums\EmailFailureCode;
use App\Enums\EmailProvider;
use App\Enums\EmailSendRunKind;
use App\Enums\EmailStatus;
use App\Enums\SubscriberStatus;
use App\Enums\TeamPermission;
use App\Http\Requests\ScheduleEmailRequest;
use App\Http\Requests\SendTestEmailRequest;
use App\Http\Requests\StoreEmailRequest;
use App\Http\Requests\UpdateEmailRequest;
use App\Models\Audience;
use App\Models\AudienceAttribute;
use App\Models\CampaignSeries;
use App\Models\Email;
use App\Models\EmailAddressHealth;
use App\Models\EmailAttachment;
use App\Models\EmailDelivery;
use App\Models\EmailLink;
use App\Models\EmailLinkTrackingAggregate;
use App\Models\EmailSendRun;
use App\Models\EmailTemplate;
use App\Models\EmailTrackingAggregate;
use App\Models\SavedSection;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\Team;
use App\Models\TeamEmailIntegration;
use App\Models\TeamSender;
use App\Services\AssistantModels;
use App\Services\InstallationState;
use App\Services\SesAccountLimits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EmailController extends Controller
{
    use FiltersCampaignRecipients, SearchesText;

    public function index(Request $request, Team $currentTeam): Response
    {
        Gate::authorize('viewAny', [Email::class, $currentTeam]);

        $filters = $this->indexFilters($request);

        $emails = $currentTeam->emails()
            ->select([
                'id',
                'uuid',
                'name',
                'subject',
                'editor',
                'audience_id',
                'segment_id',
                'last_tested_at',
                'status',
                'recipient_count',
                'send_started_at',
                'scheduled_at',
                'sent_at',
                'updated_at',
            ])
            ->with([
                'audience' => function (Relation $query) use ($currentTeam): void {
                    $query
                        ->select(['id', 'uuid', 'name'])
                        ->withCount($this->subscribedCount($currentTeam))
                        ->with(['subscribers' => function (Relation $query) use ($currentTeam): void {
                            $this->limitToRecipientPreview($query, $currentTeam);
                        }]);
                },
                'segment' => function (Relation $query) use ($currentTeam): void {
                    $query
                        ->select(['id', 'audience_id', 'uuid', 'name'])
                        ->withCount($this->subscribedCount($currentTeam))
                        ->with(['subscribers' => function (Relation $query) use ($currentTeam): void {
                            $this->limitToRecipientPreview($query, $currentTeam);
                        }]);
                },
            ])
            ->when($filters['q'] !== '', function ($query) use ($filters): void {
                $this->whereAnyColumnContains($query, ['name', 'subject'], $filters['q']);
            })
            ->when($filters['status'] !== '', function ($query) use ($filters): void {
                $this->applyCampaignStatusFilter($query, $filters['status']);
            })
            ->when($filters['editor'] !== '', fn ($query) => $query->where('editor', $filters['editor']))
            ->when($filters['audience'] !== '', function ($query) use ($filters, $currentTeam): void {
                $query->where(
                    'audience_id',
                    $this->resolveAudienceId($currentTeam, $filters['audience']) ?? 0,
                );
            })
            ->orderByDesc('updated_at')
            ->paginate(15)
            ->withQueryString();
        $processedCounts = $this->processedCounts($emails->getCollection());

        $emails = $emails
            ->through(function (Email $email) use ($processedCounts): array {
                $recipientSource = $email->segment ?? $email->audience;
                $status = $email->status === EmailStatus::Draft && $email->sent_at
                    ? EmailStatus::Sent
                    : $email->status;
                $displayStatus = $status === EmailStatus::Draft && $email->scheduled_at !== null
                    ? 'scheduled'
                    : $status->value;

                return [
                    'uuid' => $email->uuid,
                    'name' => $email->name,
                    'subject' => $email->subject,
                    'editor' => $email->editor->value,
                    'status' => $displayStatus,
                    'scheduled_at' => $email->scheduled_at?->toISOString(),
                    'audience' => $email->audience ? [
                        'uuid' => $email->audience->uuid,
                        'name' => $email->audience->name,
                    ] : null,
                    'segment' => $email->segment ? [
                        'uuid' => $email->segment->uuid,
                        'name' => $email->segment->name,
                    ] : null,
                    'recipient_count' => $status === EmailStatus::Draft || $email->recipient_count === 0
                        ? ($recipientSource->subscribed_count ?? 0)
                        : $email->recipient_count,
                    'recipients' => $recipientSource
                        ? $recipientSource->subscribers->map(fn (Subscriber $subscriber): array => [
                            'uuid' => $subscriber->uuid,
                            'avatar' => $subscriber->avatar,
                            'email' => $subscriber->email,
                        ])->values()->all()
                        : [],
                    'last_tested_at' => $email->last_tested_at?->toISOString(),
                    'progress' => $status->isActive()
                        ? (int) min(100, round($processedCounts->get($email->id, 0) / max($email->recipient_count, 1) * 100))
                        : null,
                    'updated_at' => $email->updated_at?->toISOString(),
                ];
            });

        return Inertia::render('emails/index', [
            'emails' => $emails,
            'templates' => $this->templatesFor($currentTeam),
            'audiences' => $currentTeam->audiences()
                ->orderBy('name')
                ->get(['uuid', 'name'])
                ->map(fn (Audience $audience): array => [
                    'uuid' => $audience->uuid,
                    'name' => $audience->name,
                ])
                ->values()
                ->all(),
            'filters' => $filters,
            'defaultEditor' => $currentTeam->email_editor->value,
            'canManage' => Gate::allows('create', [Email::class, $currentTeam]),
        ]);
    }

    /**
     * Finished deliveries of the listed campaigns that are still sending. The
     * index polls every few seconds while one is, so finished campaigns are
     * left out instead of recounting all of their deliveries each time.
     *
     * @param  EloquentCollection<int, Email>  $emails
     * @return SupportCollection<int, int>
     */
    private function processedCounts(EloquentCollection $emails): SupportCollection
    {
        $activeIds = $emails
            ->filter(fn (Email $email): bool => $email->status->isActive())
            ->modelKeys();

        if ($activeIds === []) {
            return collect();
        }

        return EmailDelivery::query()
            ->whereIn('email_id', $activeIds)
            ->whereNotIn('status', [EmailDeliveryStatus::Queued, EmailDeliveryStatus::Sending])
            ->toBase()
            ->selectRaw('email_id, count(*) as aggregate')
            ->groupBy('email_id')
            ->pluck('aggregate', 'email_id')
            ->map(fn (mixed $count): int => (int) $count);
    }

    public function store(StoreEmailRequest $request, Team $currentTeam): RedirectResponse
    {
        $template = $request->filled('template')
            ? EmailTemplate::query()
                ->availableTo($currentTeam)
                ->where('uuid', $request->string('template'))
                ->first()
            : null;

        $editor = $currentTeam->email_editor;

        $body = $template
            ? ['html' => $template->html, 'source' => $template->source, 'design' => $template->design]
            : EmailTemplate::blankBodyFor($editor);

        $email = $currentTeam->emails()->create([
            'campaign_series_id' => $request->filled('campaign_series')
                ? CampaignSeries::query()
                    ->whereBelongsTo($currentTeam)
                    ->where('uuid', $request->string('campaign_series'))
                    ->value('id')
                : null,
            'email_template_id' => $template?->id,
            'name' => $request->string('name'),
            'subject' => filled($template?->subject)
                ? $template->subject
                : $request->string('name')->value(),
            'preheader' => $template?->preheader,
            'editor' => $editor,
            'html' => $body['html'],
            'source' => $body['source'],
            'design' => $body['design'],
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Campaign created.')]);

        return to_route('emails.edit', ['current_team' => $currentTeam, 'email' => $email]);
    }

    public function duplicate(Team $currentTeam, Email $email, DuplicateEmail $duplicateEmail): RedirectResponse
    {
        Gate::authorize('create', [Email::class, $currentTeam]);

        $copy = $duplicateEmail->handle($email);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Campaign duplicated as a draft.')]);

        return to_route('emails.edit', ['current_team' => $currentTeam, 'email' => $copy]);
    }

    public function edit(
        Request $request,
        Team $currentTeam,
        Email $email,
        BuildSendReadiness $sendReadiness,
        BuildMediaLibrary $mediaLibrary,
        AssistantModels $assistantModels,
    ): Response|RedirectResponse {
        Gate::authorize('view', $email);

        if ($email->status !== EmailStatus::Draft) {
            return to_route('emails.show', [$currentTeam, $email]);
        }

        $email->loadMissing([
            'audience:id,uuid,name',
            'segment:id,uuid,name',
            'attachments:id,uuid,email_id,original_name,mime_type,size',
        ]);

        $senders = $currentTeam->verifiedSenders()
            ->orderByDesc('email_verified_at')
            ->oldest('id')
            ->get();

        $selectedSenderUuid = null;

        if ($email->from_name === null && $email->from_address === null && $email->reply_to === null) {
            $selectedSenderUuid = UpdateEmailRequest::AUDIENCE_DEFAULT_SENDER;
        } elseif ($email->from_address !== null) {
            $selectedSenderUuid = $senders
                ->first(fn (TeamSender $sender): bool => strcasecmp($sender->email, trim($email->from_address)) === 0)
                ?->uuid;
        }

        if ($selectedSenderUuid === null
            && ($email->from_name !== null || $email->from_address !== null || $email->reply_to !== null)) {
            $selectedSenderUuid = UpdateEmailRequest::CURRENT_SENDER;
        }

        return Inertia::render('emails/edit', [
            'email' => [
                'uuid' => $email->uuid,
                'name' => $email->name,
                'subject' => $email->subject,
                'preheader' => $email->preheader,
                'from_name' => $email->from_name,
                'from_address' => $email->from_address,
                'reply_to' => $email->reply_to,
                'editor' => $email->editor->value,
                'html' => $email->html ?? '',
                'source' => $email->source ?? ($email->editor->usesSource() ? ($email->html ?? '') : ''),
                'plain_text' => $email->plain_text ?? '',
                'query_string' => $email->query_string ?? '',
                'track_clicks' => $email->track_clicks,
                'track_opens' => $email->track_opens,
                'design' => $email->design,
                'audience' => $email->audience?->uuid,
                'segment' => $email->segment?->uuid,
                'last_tested_at' => $email->last_tested_at?->toISOString(),
                'last_test' => $this->lastTestPayload($email),
                'scheduled_at' => $email->scheduled_at?->toISOString(),
                'schedule_error' => $email->schedule_error,
                'updated_at' => $email->updated_at?->toISOString(),
                'attachments' => $email->attachments->map(fn ($attachment): array => [
                    'uuid' => $attachment->uuid,
                    'name' => $attachment->original_name,
                    'mime_type' => $attachment->mime_type,
                    'size' => $attachment->size,
                    'size_label' => Number::fileSize($attachment->size),
                ])->values(),
            ],
            'attachmentLimitMegabytes' => EmailAttachment::maxTotalMegabytes(),
            'sendReadiness' => $sendReadiness->handle($email),
            'audiences' => $currentTeam->audiences()
                ->withCount($this->subscribedCount($currentTeam))
                ->with([
                    'audienceAttributes' => fn (Relation $query) => $query
                        ->select(['id', 'audience_id', 'name', 'key'])
                        ->orderBy('position'),
                    'segments' => fn (Relation $query) => $query
                        ->select(['id', 'audience_id', 'uuid', 'name'])
                        ->withCount($this->subscribedCount($currentTeam))
                        ->orderByRaw('LOWER(name)'),
                ])
                ->orderByRaw('LOWER(name)')
                ->get()
                ->map(fn (Audience $audience) => [
                    'uuid' => $audience->uuid,
                    'name' => $audience->name,
                    'from_name' => $audience->from_name,
                    'from_address' => $audience->from_address,
                    'reply_to' => $audience->reply_to,
                    'subscribed_count' => $audience->subscribed_count,
                    'attributes' => $audience->audienceAttributes
                        ->map(fn (AudienceAttribute $attribute): array => [
                            'name' => $attribute->name,
                            'key' => $attribute->key,
                        ])
                        ->values(),
                    'segments' => $audience->segments
                        ->map(fn (Segment $segment) => [
                            'uuid' => $segment->uuid,
                            'name' => $segment->name,
                            'subscribed_count' => $segment->subscribed_count,
                        ])
                        ->values(),
                ]),
            'senders' => $senders
                ->map(fn (TeamSender $sender): array => [
                    'uuid' => $sender->uuid,
                    'name' => $sender->name,
                    'email' => $sender->email,
                    'reply_to' => $sender->reply_to,
                ])
                ->values()
                ->all(),
            'selectedSenderUuid' => $selectedSenderUuid,
            'defaults' => [
                'from_name' => $currentTeam->email_from_name ?? config('mail.from.name'),
                'from_address' => $currentTeam->email_from_address ?? config('mail.from.address'),
                'reply_to' => $currentTeam->email_reply_to,
            ],
            'canManage' => Gate::allows('update', $email),
            'canAddFields' => Gate::allows('update', $email)
                && $request->user()?->hasTeamPermission($currentTeam, TeamPermission::ManageAudience) === true,
            'attributeTypes' => AudienceAttributeType::options(),
            'tags' => $currentTeam->tags()
                ->orderByRaw('LOWER(name)')
                ->get(['uuid', 'name'])
                ->map(fn (Tag $tag): array => ['uuid' => $tag->uuid, 'name' => $tag->name])
                ->values(),
            'assistantModels' => Gate::allows('update', $email) ? $assistantModels->options() : [],
            'mediaLibrary' => fn (): ?array => $email->editor === EmailEditor::Builder
                ? $mediaLibrary->handle($currentTeam)
                : null,
            'savedSections' => fn (): array => $email->editor === EmailEditor::Builder
                ? SavedSection::forEditor($currentTeam)
                : [],
        ]);
    }

    public function update(UpdateEmailRequest $request, Team $currentTeam, Email $email): RedirectResponse
    {
        abort_unless($email->status === EmailStatus::Draft, 409, __('A queued campaign can no longer be edited.'));

        // A draft keeps the editor it was composed in; the team setting only picks it for new drafts.
        $editor = $email->editor;
        $senderAttributes = [];

        if ($request->has('sender_uuid')) {
            $senderUuid = $request->validated('sender_uuid');

            if ($senderUuid === UpdateEmailRequest::CURRENT_SENDER) {
                $senderAttributes = [];
            } elseif ($senderUuid === UpdateEmailRequest::AUDIENCE_DEFAULT_SENDER) {
                $senderAttributes = [
                    'from_name' => null,
                    'from_address' => null,
                    'reply_to' => null,
                ];
            } else {
                $sender = $currentTeam->verifiedSenders()
                    ->where('uuid', $senderUuid)
                    ->firstOrFail();

                $senderAttributes = [
                    'from_name' => $sender->name,
                    'from_address' => $sender->email,
                    'reply_to' => $sender->reply_to,
                ];
            }
        }

        $email->update([
            ...$request->safe()->only([
                'name',
                'subject',
                'preheader',
                'html',
                'source',
                'plain_text',
                'query_string',
                'track_clicks',
                'track_opens',
            ]),
            ...$senderAttributes,
            'source' => $editor->usesSource() ? $request->input('source') : null,
            'plain_text' => $editor === EmailEditor::PlainText
                ? $request->input('source')
                : $request->input('plain_text'),
            // Other editors only edit the rendered markup. A block document the
            // draft already has is kept, so switching the workspace editor back
            // to the builder finds it again instead of an empty canvas.
            'design' => $editor === EmailEditor::Builder ? $request->input('design') : $email->design,
            'audience_id' => $this->resolveAudienceId($currentTeam, $request->input('audience')),
            'segment_id' => $this->resolveSegmentId($currentTeam, $request->input('segment')),
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Campaign saved.')]);

        return back();
    }

    public function previewAndSend(
        Team $currentTeam,
        Email $email,
        BuildTrackedEmailHtml $trackedHtml,
        RenderCampaignContent $renderer,
        LintCampaignContent $lintContent,
        BuildSendReadiness $sendReadiness,
    ): Response|RedirectResponse {
        Gate::authorize('send', $email);

        if ($email->status !== EmailStatus::Draft) {
            return to_route('emails.show', [$currentTeam, $email]);
        }

        if ($email->audience_id === null) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => __('Choose recipients before previewing this campaign.'),
            ]);

            return to_route('emails.edit', [$currentTeam, $email]);
        }

        $recipientQuery = $this->composePreviewRecipients($email);
        $recipient = (clone $recipientQuery)
            ->orderBy('subscribers.email')
            ->orderBy('subscribers.id')
            ->first();

        if (! $recipient) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => __('This campaign has no subscribed recipients.'),
            ]);

            return to_route('emails.edit', [$currentTeam, $email]);
        }

        return Inertia::render('emails/preview-and-send', [
            'campaign' => [
                'uuid' => $email->uuid,
                'name' => $email->name,
                'subject' => $email->subject,
                'from_name' => $email->resolvedFromName(),
                'from_address' => $email->resolvedFromAddress(),
                'last_test' => $this->lastTestPayload($email),
                'scheduled_at' => $email->scheduled_at?->toISOString(),
                'share_url' => $email->share_token === null
                    ? null
                    : route('public.web_view.shared', $email->share_token),
            ],
            'sendReadiness' => $sendReadiness->handle($email),
            // Deferred: the SES quota needs an AWS call the page must not wait on.
            'sesQuota' => Inertia::defer(fn (): ?array => ($integration = $currentTeam->emailIntegration()->first()) instanceof TeamEmailIntegration
                && $integration->isVerified()
                ? app(SesAccountLimits::class)->fetch($integration)
                : null),
            // Compared with the SES rate client-side: 0 means this server sends unthrottled.
            'sendRatePerSecond' => max(0, (int) config('delivery.rate_limit.per_second')),
            'recipientCount' => (clone $recipientQuery)->count(),
            'suppressedRecipients' => $this->suppressedRecipients($email),
            'unconfirmedRecipients' => $this->campaignSubscribers($email)
                ->where('subscribers.status', SubscriberStatus::Subscribed)
                ->whereNull('subscribers.subscribed_at')
                ->count(),
            'missingUnsubscribe' => ! $trackedHtml->authorPlacedUnsubscribe($email->html ?? ''),
            'contentIssues' => $lintContent->handle($email),
            'preview' => $this->composePreviewPayload(
                $email,
                $recipient,
                $recipientQuery,
                '',
                $trackedHtml,
                $renderer,
            ),
        ]);
    }

    public function composePreview(
        Request $request,
        Team $currentTeam,
        Email $email,
        BuildTrackedEmailHtml $trackedHtml,
        RenderCampaignContent $renderer,
    ): JsonResponse {
        Gate::authorize('send', $email);
        abort_unless($email->status === EmailStatus::Draft, 409, __('A queued campaign can no longer be previewed.'));

        $validated = $request->validate([
            'recipient' => ['nullable', 'string', 'uuid'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        if ($email->audience_id === null) {
            throw ValidationException::withMessages([
                'email' => __('Choose recipients before previewing this campaign.'),
            ]);
        }

        $recipientQuery = $this->composePreviewRecipients($email);
        $recipient = filled($validated['recipient'] ?? null)
            ? (clone $recipientQuery)->where('uuid', $validated['recipient'])->firstOrFail()
            : (clone $recipientQuery)->orderBy('email')->orderBy('id')->first();

        if (! $recipient) {
            throw ValidationException::withMessages([
                'email' => __('This campaign has no subscribed recipients.'),
            ]);
        }

        return response()->json($this->composePreviewPayload(
            $email,
            $recipient,
            $recipientQuery,
            Str::of($validated['q'] ?? '')->trim()->toString(),
            $trackedHtml,
            $renderer,
        ));
    }

    public function sendTest(
        SendTestEmailRequest $request,
        Team $currentTeam,
        Email $email,
        QueueCampaignTestEmail $queueTestEmail,
    ): RedirectResponse {
        abort_unless($email->status === EmailStatus::Draft, 409, __('A queued campaign can no longer send test copies.'));

        $queueTestEmail->handle($email, $request->string('to')->value());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Test email queued for :address.', ['address' => $request->string('to')->value()]),
        ]);

        return back();
    }

    public function send(Team $currentTeam, Email $email, StartEmailSend $startEmailSend): RedirectResponse
    {
        Gate::authorize('send', $email);
        $startEmailSend->handle($email);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Campaign queued for delivery.')]);

        return to_route('emails.show', [$currentTeam, $email]);
    }

    public function schedule(ScheduleEmailRequest $request, Team $currentTeam, Email $email, ScheduleEmailSend $schedules): RedirectResponse
    {
        $schedules->schedule($email, $request->sendAt());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Campaign scheduled.')]);

        return to_route('emails.edit', [$currentTeam, $email]);
    }

    public function unschedule(Team $currentTeam, Email $email, ScheduleEmailSend $schedules): RedirectResponse
    {
        Gate::authorize('send', $email);
        $schedules->cancel($email);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Schedule cancelled. The campaign is a draft again.')]);

        return back();
    }

    public function retry(Request $request, Team $currentTeam, Email $email, RetryEmailDeliveries $retry): RedirectResponse
    {
        Gate::authorize('send', $email);
        $retry->handle($email, includeUnconfirmed: $request->boolean('include_unconfirmed'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Failed deliveries queued again.')]);

        return back();
    }

    public function stop(Team $currentTeam, Email $email, StopEmailSend $stopEmailSend): RedirectResponse
    {
        Gate::authorize('send', $email);
        $cancelled = $stopEmailSend->handle($email);

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice(
            'Sending stopped. :count recipient will not receive this campaign.|Sending stopped. :count recipients will not receive this campaign.',
            $cancelled,
        )]);

        return back();
    }

    public function queueRemaining(Team $currentTeam, Email $email, QueueRemainingRecipients $queueRemaining): RedirectResponse
    {
        Gate::authorize('send', $email);
        $queueRemaining->handle($email);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Remaining recipients queued.')]);

        return back();
    }

    public function retryDelivery(Request $request, Team $currentTeam, Email $email, EmailDelivery $delivery, RetryEmailDeliveries $retry): RedirectResponse
    {
        Gate::authorize('send', $email);
        $retry->handle($email, [$delivery->id], $request->boolean('include_unconfirmed'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Delivery queued again.')]);

        return back();
    }

    public function show(
        Team $currentTeam,
        Email $email,
        BuildCampaignInsights $campaignInsights,
    ): Response|RedirectResponse {
        if (($redirect = $this->prepareReport($currentTeam, $email)) !== null) {
            return $redirect;
        }

        return Inertia::render('emails/show', [
            ...$this->campaignReportProps($email),
            'insights' => $campaignInsights->handle($email),
        ]);
    }

    public function recipients(Request $request, Team $currentTeam, Email $email): Response|RedirectResponse
    {
        if (($redirect = $this->prepareReport($currentTeam, $email)) !== null) {
            return $redirect;
        }

        $props = $this->campaignReportProps($email);
        $recipientFilter = $this->recipientFilter($request);
        $search = $this->recipientSearch($request);

        return Inertia::render('emails/recipients', [
            ...$props,
            'filters' => [
                'status' => $recipientFilter,
                'q' => $search,
            ],
            'filterCounts' => $this->recipientFilterCounts($email, $search),
            'recipients' => $this->recipientsPaginator($email, $recipientFilter, $props['canManage'], $search),
        ]);
    }

    public function links(Team $currentTeam, Email $email): Response|RedirectResponse
    {
        if (($redirect = $this->prepareReport($currentTeam, $email)) !== null) {
            return $redirect;
        }

        return Inertia::render('emails/links', [
            ...$this->campaignReportProps($email),
            'links' => $email->links()
                ->with('trackingAggregate:id,email_link_id,total_clicks_count,unique_clicks_count')
                ->orderBy('position')
                ->get()
                ->map(function (EmailLink $link): array {
                    $trackingAggregate = $link->getRelation('trackingAggregate');

                    return [
                        'uuid' => $link->uuid,
                        'url' => $link->url,
                        'clicks' => $trackingAggregate instanceof EmailLinkTrackingAggregate
                            ? $trackingAggregate->total_clicks_count
                            : 0,
                        'unique_clicks' => $trackingAggregate instanceof EmailLinkTrackingAggregate
                            ? $trackingAggregate->unique_clicks_count
                            : 0,
                    ];
                }),
        ]);
    }

    public function preview(Team $currentTeam, Email $email): Response|RedirectResponse
    {
        if (($redirect = $this->prepareReport($currentTeam, $email)) !== null) {
            return $redirect;
        }

        return Inertia::render('emails/preview', $this->campaignReportProps($email));
    }

    public function destroy(Team $currentTeam, Email $email): RedirectResponse
    {
        Gate::authorize('delete', $email);
        $email->attachments->each(fn ($attachment) => Storage::disk($attachment->disk)->delete($attachment->path));
        $email->attachments()->delete();
        $email->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Campaign deleted.')]);

        return to_route('emails.index', ['current_team' => $currentTeam]);
    }

    /**
     * The latest test copy's real outcome, so the page can say it arrived or
     * why it did not; null before the first test.
     *
     * @return array{status: string, recipient: string|null, error: string|null, tested_at: string|null}|null
     */
    private function lastTestPayload(Email $email): ?array
    {
        return $email->last_test_status === null ? null : [
            'status' => $email->last_test_status->value,
            'recipient' => $email->last_test_recipient,
            'error' => $email->last_test_error,
            'tested_at' => $email->last_tested_at?->toISOString(),
        ];
    }

    private function prepareReport(Team $currentTeam, Email $email): ?RedirectResponse
    {
        Gate::authorize('view', $email);

        return $email->status === EmailStatus::Draft
            ? to_route('emails.edit', [$currentTeam, $email])
            : null;
    }

    /**
     * @return array{campaign: array<string, mixed>, metrics: array<string, int|float|string|bool|null>, sendRuns: list<array{kind: string, recipient_count: int, processed: int, failed: int, started_at: string, finished_at: string|null}>, failureCauses: list<array{code: string, label: string, count: int}>, canManage: bool}
     */
    private function campaignReportProps(Email $email): array
    {
        $email->loadMissing([
            'audience:id,uuid,name',
            'segment:id,uuid,name',
            'trackingAggregate:id,email_id,unique_opens_count,unique_clicks_count',
        ]);
        $trackingAggregate = $email->getRelation('trackingAggregate');
        $deliveries = $email->deliveries();
        $recipientCount = max($email->recipient_count, 1);
        $totals = $this->deliveryTotals($email);
        $processedCount = $totals['processed'];
        $openedCount = $trackingAggregate instanceof EmailTrackingAggregate
            ? $trackingAggregate->unique_opens_count
            : 0;
        $clickedCount = $trackingAggregate instanceof EmailTrackingAggregate
            ? $trackingAggregate->unique_clicks_count
            : 0;
        $sesRecipientCount = $totals['ses_recipients'];
        $deliveredCount = $totals['delivered'];
        $deliveryFeedback = match (true) {
            $sesRecipientCount === 0 => 'unavailable',
            $sesRecipientCount < $email->recipient_count => 'partial',
            default => 'available',
        };
        $bouncedCount = $totals['bounced'];
        $complainedCount = $totals['complained'];
        $unsubscribedCount = $totals['unsubscribed'];
        $failedCount = $totals['failed'];
        $sendRuns = $this->sendRunHistory($email);
        $currentRun = $sendRuns[0] ?? null;
        $progress = $email->status->isActive() ? $this->sendProgress($email, $currentRun) : null;
        $retryingCount = (clone $deliveries)
            ->where('status', EmailDeliveryStatus::Queued)
            ->whereHas('attempts', fn (Builder $attempts) => $attempts->where('status', EmailDeliveryStatus::Failed))
            ->count();
        $retryableCount = (clone $deliveries)->retryableFor($email->team)->count();
        $unconfirmedRetryableCount = (clone $deliveries)->retryableFor($email->team)->unconfirmed()->count();
        $deliveryTransports = (clone $deliveries)
            ->select(['provider', 'uses_team_email_integration'])
            ->distinct()
            ->get();
        $hasMixedTransports = $deliveryTransports->count() > 1;

        return [
            'campaign' => [
                'uuid' => $email->uuid,
                'name' => $email->name,
                'subject' => $email->subject,
                'preheader' => $email->preheader,
                'html' => $email->html ?? '',
                'status' => $email->status->value,
                'provider' => $hasMixedTransports ? 'mixed' : $deliveryTransports->first()?->provider,
                'uses_team_email_integration' => $deliveryTransports->contains(
                    fn (EmailDelivery $delivery): bool => $delivery->uses_team_email_integration,
                ),
                'audience' => $email->audience?->name,
                'segment' => $email->segment?->name,
                'recipient_count' => $email->recipient_count,
                'send_started_at' => $email->send_started_at?->toISOString(),
                'sent_at' => $email->sent_at?->toISOString(),
                // A link made on the draft outlives the send, so the people
                // who may manage it can still see and disable it here.
                'share_url' => $email->share_token !== null && Gate::allows('update', $email)
                    ? route('public.web_view.shared', $email->share_token)
                    : null,
            ],
            'metrics' => [
                'processed' => $processedCount,
                'progress' => (int) round(($processedCount / $recipientCount) * 100),
                'delivered' => $deliveredCount,
                'opened' => $openedCount,
                'clicked' => $clickedCount,
                'bounced' => $bouncedCount,
                'complained' => $complainedCount,
                'unsubscribed' => $unsubscribedCount,
                'failed' => $failedCount,
                'retrying' => $retryingCount,
                'cancelled' => $totals['cancelled'],
                'unqueued' => app(QueueRemainingRecipients::class)->remainingCount($email),
                'retryable' => $retryableCount,
                'unconfirmed' => $unconfirmedRetryableCount,
                'run_kind' => $currentRun['kind'] ?? null,
                'run_recipient_count' => $currentRun['recipient_count'] ?? null,
                'run_processed' => $currentRun['processed'] ?? null,
                'run_failed' => $currentRun['failed'] ?? null,
                'last_activity_at' => $progress['last_activity_at'] ?? null,
                'stalled' => $progress['stalled'] ?? false,
                'worker_state' => $progress['worker_state'] ?? null,
                'eta_seconds' => $progress['eta_seconds'] ?? null,
                'delivery_feedback' => $deliveryFeedback,
                'feedback_recipient_count' => $sesRecipientCount,
                'delivery_rate' => $sesRecipientCount === 0
                    ? null
                    : round(($deliveredCount / $sesRecipientCount) * 100, 1),
                'open_rate' => round(($openedCount / $recipientCount) * 100, 1),
                'click_rate' => round(($clickedCount / $recipientCount) * 100, 1),
            ],
            'sendRuns' => $sendRuns,
            'failureCauses' => $this->failureCauses($email),
            'canManage' => Gate::allows('send', $email),
        ];
    }

    /**
     * The campaign's delivery counts by outcome, in one pass over its
     * deliveries instead of one count query each.
     *
     * @return array{processed: int, ses_recipients: int, delivered: int, bounced: int, complained: int, unsubscribed: int, failed: int, cancelled: int}
     */
    private function deliveryTotals(Email $email): array
    {
        $sesProviders = array_map(
            fn (EmailProvider $provider): string => $provider->value,
            EmailProvider::withSesFeedback(),
        );
        $sesPlaceholders = implode(', ', array_fill(0, count($sesProviders), '?'));

        $row = $email->deliveries()
            ->toBase()
            ->selectRaw('count(case when status not in (?, ?) then 1 end) as processed', [
                EmailDeliveryStatus::Queued->value,
                EmailDeliveryStatus::Sending->value,
            ])
            ->selectRaw("count(case when provider in ({$sesPlaceholders}) then 1 end) as ses_recipients", $sesProviders)
            ->selectRaw("count(case when provider in ({$sesPlaceholders}) and delivered_at is not null then 1 end) as delivered", $sesProviders)
            ->selectRaw('count(case when status = ? then 1 end) as bounced', [EmailDeliveryStatus::Bounced->value])
            ->selectRaw('count(case when status = ? then 1 end) as complained', [EmailDeliveryStatus::Complained->value])
            ->selectRaw('count(case when unsubscribed_at is not null then 1 end) as unsubscribed')
            ->selectRaw('count(case when status in (?, ?) then 1 end) as failed', [
                EmailDeliveryStatus::Failed->value,
                EmailDeliveryStatus::Rejected->value,
            ])
            ->selectRaw('count(case when status = ? then 1 end) as cancelled', [EmailDeliveryStatus::Cancelled->value])
            ->first();

        return [
            'processed' => (int) ($row->processed ?? 0),
            'ses_recipients' => (int) ($row->ses_recipients ?? 0),
            'delivered' => (int) ($row->delivered ?? 0),
            'bounced' => (int) ($row->bounced ?? 0),
            'complained' => (int) ($row->complained ?? 0),
            'unsubscribed' => (int) ($row->unsubscribed ?? 0),
            'failed' => (int) ($row->failed ?? 0),
            'cancelled' => (int) ($row->cancelled ?? 0),
        ];
    }

    /**
     * Failed, rejected and delayed deliveries grouped by why, most common
     * first. Deliveries from before failure codes existed count as "Other".
     *
     * @return list<array{code: string, label: string, count: int}>
     */
    private function failureCauses(Email $email): array
    {
        $rows = $email->deliveries()
            ->whereIn('status', EmailDeliveryStatus::failedOrDelayed())
            ->toBase()
            ->selectRaw('failure_code, count(*) as deliveries')
            ->groupBy('failure_code')
            ->get();
        $counts = [];

        foreach ($rows as $row) {
            $code = EmailFailureCode::tryFrom((string) $row->failure_code) ?? EmailFailureCode::Unknown;
            $counts[$code->value] = ($counts[$code->value] ?? 0) + (int) $row->deliveries;
        }

        arsort($counts);
        $causes = [];

        foreach ($counts as $code => $count) {
            $causes[] = ['code' => $code, 'label' => EmailFailureCode::from($code)->label(), 'count' => $count];
        }

        return $causes;
    }

    /**
     * Minutes without any delivery finishing before an in-flight send is
     * reported as stalled. Well below the recovery sweep, so the sender sees
     * the problem before emails:resume acts on it.
     */
    private const int STALL_WARNING_MINUTES = 5;

    /**
     * How an in-flight send is moving: when a delivery last finished, whether
     * it has gone quiet, whether queue workers are running, and a rough ETA
     * from the pace of the last five minutes.
     *
     * @param  array{kind: string, recipient_count: int, processed: int, failed: int, started_at: string, finished_at: string|null}|null  $currentRun
     * @return array{last_activity_at: string|null, stalled: bool, worker_state: string, eta_seconds: int|null}
     */
    private function sendProgress(Email $email, ?array $currentRun): array
    {
        $deliveries = $email->deliveries()
            ->when($currentRun !== null && $currentRun['kind'] !== EmailSendRunKind::Initial->value, fn (Builder $query) => $query
                ->where('email_send_run_id', $email->sendRuns()->latest('id')->value('id')));
        $finished = (clone $deliveries)->whereNotIn('status', [EmailDeliveryStatus::Queued, EmailDeliveryStatus::Sending]);
        $lastActivity = (clone $finished)->max('updated_at');
        $lastActivityAt = is_string($lastActivity) || $lastActivity instanceof \DateTimeInterface
            ? Carbon::parse($lastActivity)
            : null;
        $startedAt = $email->send_started_at ?? now();
        $quietSince = $lastActivityAt ?? $startedAt;
        $recentlyFinished = (clone $finished)->where('updated_at', '>=', now()->subMinutes(5))->count();
        $remaining = (clone $deliveries)->whereIn('status', [EmailDeliveryStatus::Queued, EmailDeliveryStatus::Sending])->count();

        return [
            'last_activity_at' => $lastActivityAt?->toISOString(),
            'stalled' => $quietSince->lt(now()->subMinutes(self::STALL_WARNING_MINUTES)),
            'worker_state' => app(InstallationState::class)->workerState(),
            'eta_seconds' => $recentlyFinished > 0 && $remaining > 0
                ? (int) ceil($remaining / ($recentlyFinished / 300))
                : null,
        ];
    }

    /**
     * Every pass over the campaign, newest first: the first send and each
     * deliberate retry, with how many of its deliveries have finished and
     * failed. A delivery counts toward the run that last queued it.
     *
     * @return list<array{kind: string, recipient_count: int, processed: int, failed: int, started_at: string, finished_at: string|null}>
     */
    private function sendRunHistory(Email $email): array
    {
        $totals = $email->deliveries()
            ->whereNotNull('email_send_run_id')
            ->toBase()
            ->select('email_send_run_id')
            ->selectRaw('count(case when status not in (?, ?) then 1 end) as processed', [
                EmailDeliveryStatus::Queued->value,
                EmailDeliveryStatus::Sending->value,
            ])
            ->selectRaw('count(case when status in (?, ?) then 1 end) as failed', [
                EmailDeliveryStatus::Failed->value,
                EmailDeliveryStatus::Rejected->value,
            ])
            ->groupBy('email_send_run_id')
            ->get()
            ->keyBy('email_send_run_id');

        return array_values($email->sendRuns()
            ->latest('id')
            ->get()
            ->map(fn (EmailSendRun $run): array => [
                'kind' => $run->kind->value,
                'recipient_count' => $run->recipient_count,
                'processed' => (int) ($totals->get($run->id)->processed ?? 0),
                'failed' => (int) ($totals->get($run->id)->failed ?? 0),
                'started_at' => $run->started_at->toISOString(),
                'finished_at' => $run->finished_at?->toISOString(),
            ])
            ->all());
    }

    /**
     * @return LengthAwarePaginator<int, covariant array{uuid: string, avatar: string|null, email: string, name: string|null, status: string, opens: int, clicks: int, failure_reason: string|null, sent_at: string|null, can_retry: bool, retry_blocked_reason: string|null, unconfirmed: bool}>
     */
    private function recipientsPaginator(Email $email, ?string $recipientFilter, bool $canManage, string $search = ''): LengthAwarePaginator
    {
        $recipients = $email->deliveries()
            ->with(['subscriber:id,uuid,status,subscribed_at'])
            ->tap(fn (Builder $query) => $this->applyRecipientFilter($query, $recipientFilter, $email->team))
            ->tap(fn (Builder $query) => $this->applyRecipientSearch($query, $search))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        $page = $recipients->getCollection();
        $retryableIds = $email->status->isActive() ? [] : $email->deliveries()
            ->retryableFor($email->team)
            ->whereKey($page->modelKeys())
            ->pluck('email_deliveries.id')
            ->all();
        $suppressedAddresses = array_values(EmailAddressHealth::query()
            ->suppressedFor($email->team)
            ->whereIn('email_address_healths.email', $page->pluck('email_address'))
            ->get(['email_address_healths.email'])
            ->map(fn (EmailAddressHealth $health): string => $health->email)
            ->all());

        return $recipients->through(function (EmailDelivery $delivery) use ($canManage, $email, $retryableIds, $suppressedAddresses): array {
            $retryable = in_array($delivery->id, $retryableIds, true);

            return [
                'uuid' => $delivery->uuid,
                'avatar' => $delivery->subscriber?->avatar,
                'email' => $delivery->email_address,
                'name' => trim($delivery->first_name.' '.$delivery->last_name) ?: null,
                'status' => $delivery->status->value,
                'opens' => $delivery->opens_count,
                'clicks' => $delivery->clicks_count,
                'failure_reason' => $delivery->failure_reason,
                'sent_at' => $delivery->sent_at?->toISOString(),
                'can_retry' => $canManage && $retryable,
                'retry_blocked_reason' => $retryable
                    ? null
                    : $this->retryBlockedReason($email, $delivery, $suppressedAddresses),
                'unconfirmed' => $delivery->isUnconfirmed(),
            ];
        });
    }

    /**
     * Why a report row cannot be retried, or null when there is nothing to
     * retry. Eligibility itself comes from EmailDelivery::scopeRetryableFor;
     * this only names the check that failed.
     *
     * @param  list<string>  $suppressedAddresses
     */
    private function retryBlockedReason(Email $email, EmailDelivery $delivery, array $suppressedAddresses): ?string
    {
        if ($delivery->status === EmailDeliveryStatus::Bounced) {
            return __('Permanent bounces are never retried.');
        }

        if ($delivery->status === EmailDeliveryStatus::Complained) {
            return __('Spam complaints are never retried.');
        }

        if ($delivery->status === EmailDeliveryStatus::Delayed) {
            return __('Temporary bounces are not retried. The address is suppressed after :count in a row.', [
                'count' => RecordEmailAddressHealth::CONSECUTIVE_SOFT_BOUNCE_LIMIT,
            ]);
        }

        if (! $delivery->status->isRetryable()) {
            return null;
        }

        return match (true) {
            $email->status->isActive() => __('Wait until this campaign finishes sending.'),
            $delivery->subscriber === null => __('This recipient was removed from the audience.'),
            $delivery->subscriber->status !== SubscriberStatus::Subscribed => __('This recipient has unsubscribed.'),
            $delivery->subscriber->isPendingConfirmation() => __('This recipient has not confirmed their subscription yet.'),
            in_array($delivery->email_address, $suppressedAddresses, true) => __('This address is suppressed after it bounced or reported a spam complaint.'),
            default => __('This delivery cannot be retried.'),
        };
    }

    /**
     * @return array{q: string, status: string, editor: string, audience: string}
     */
    private function indexFilters(Request $request): array
    {
        $status = $request->string('status')->toString();
        $editor = $request->string('editor')->toString();
        $statusEnum = EmailStatus::tryFrom($status);
        $editorEnum = EmailEditor::tryFrom($editor);

        return [
            'q' => $request->string('q')->trim()->toString(),
            'status' => match (true) {
                $status === 'scheduled' => 'scheduled',
                $statusEnum instanceof EmailStatus => $statusEnum->value,
                default => '',
            },
            'editor' => $editorEnum instanceof EmailEditor ? $editorEnum->value : '',
            'audience' => $request->string('audience')->trim()->toString(),
        ];
    }

    /**
     * @param  Builder<Email>  $query
     */
    private function applyCampaignStatusFilter(Builder $query, string $status): void
    {
        if ($status === EmailStatus::Sent->value) {
            $query->where(function (Builder $inner): void {
                $inner->where('status', EmailStatus::Sent)
                    ->orWhere(function (Builder $draft): void {
                        $draft->where('status', EmailStatus::Draft)
                            ->whereNotNull('sent_at');
                    });
            });

            return;
        }

        if ($status === EmailStatus::Draft->value) {
            $query->where('status', EmailStatus::Draft)
                ->whereNull('sent_at')
                ->whereNull('scheduled_at');

            return;
        }

        if ($status === 'scheduled') {
            $query->where('status', EmailStatus::Draft)
                ->whereNotNull('scheduled_at');

            return;
        }

        $query->where('status', $status);
    }

    /**
     * The starter templates plus the team's own, ready for the compose picker.
     *
     * @return list<array{uuid: string, name: string, description: string|null, editor: 'builder'|'html'|'plain_text'|'markdown', is_starter: bool}>
     */
    protected function templatesFor(Team $team): array
    {
        $templates = EmailTemplate::query()
            ->availableTo($team)
            ->where('editor', $team->email_editor->value)
            ->orderedForPicker()
            ->get()
            ->all();

        return array_values(array_map(fn (EmailTemplate $template): array => [
            'uuid' => $template->uuid,
            'name' => $template->name,
            'description' => $template->description,
            'editor' => $template->editor->value,
            'is_starter' => $template->isStarter(),
        ], $templates));
    }

    /**
     * A withCount clause for the people an email would actually reach. Shared
     * by audiences and segments, which both count through `subscribers`, and
     * matching StartEmailSend so suppressed addresses are never counted.
     *
     * @return array<string, callable(Builder<Subscriber>): mixed>
     */
    protected function subscribedCount(Team $team): array
    {
        return [
            'subscribers as subscribed_count' => fn (Builder $query) => $query->scopes(['sendableFor' => [$team]]),
        ];
    }

    /** @return Builder<Subscriber> */
    private function composePreviewRecipients(Email $email): Builder
    {
        return $this->campaignSubscribers($email)->sendableFor($email->team);
    }

    /**
     * Everyone in the campaign's audience or segment, before any status or
     * suppression filtering.
     *
     * @return Builder<Subscriber>
     */
    private function campaignSubscribers(Email $email): Builder
    {
        return Subscriber::query()
            ->where('audience_id', $email->audience_id)
            ->when(
                $email->segment_id !== null,
                fn (Builder $query) => $query->whereHas(
                    'segments',
                    fn (Builder $segment) => $segment->whereKey($email->segment_id),
                ),
            );
    }

    /**
     * Confirmed recipients the send will skip because the workspace
     * suppressed their address, grouped by why it was suppressed.
     *
     * @return array{count: int, reasons: list<array{label: string, count: int}>}
     */
    private function suppressedRecipients(Email $email): array
    {
        $reasons = array_values(EmailAddressHealth::query()
            ->suppressedFor($email->team)
            ->whereIn(
                'email_address_healths.email',
                $this->campaignSubscribers($email)
                    ->where('subscribers.status', SubscriberStatus::Subscribed)
                    ->whereNotNull('subscribers.subscribed_at')
                    ->select('subscribers.email'),
            )
            ->toBase()
            ->selectRaw('reason, count(*) as recipients')
            ->groupBy('reason')
            ->orderByDesc('recipients')
            ->orderBy('reason')
            ->get()
            ->map(fn (object $row): array => [
                'label' => EmailAddressHealthReason::tryFrom((string) $row->reason)?->label() ?? __('Suppressed'),
                'count' => (int) $row->recipients,
            ])
            ->all());

        return [
            'count' => array_sum(array_column($reasons, 'count')),
            'reasons' => $reasons,
        ];
    }

    /** @return array{uuid: string, name: string, email: string, label: string} */
    private function composePreviewRecipient(Subscriber $subscriber): array
    {
        $name = Str::of($subscriber->first_name.' '.$subscriber->last_name)
            ->squish()
            ->toString();

        return [
            'uuid' => $subscriber->uuid,
            'name' => $name !== '' ? $name : $subscriber->email,
            'email' => $subscriber->email,
            'label' => $name !== '' ? $name.' · '.$subscriber->email : $subscriber->email,
        ];
    }

    /**
     * @param  Builder<Subscriber>  $recipientQuery
     * @return array{
     *     recipient: array{uuid: string, name: string, email: string, label: string},
     *     recipients: list<array{uuid: string, name: string, email: string, label: string}>,
     *     navigation: array{previous: ?string, next: ?string, position: int},
     *     subject: string,
     *     preheader: ?string,
     *     html: string
     * }
     */
    private function composePreviewPayload(
        Email $email,
        Subscriber $recipient,
        Builder $recipientQuery,
        string $search,
        BuildTrackedEmailHtml $trackedHtml,
        RenderCampaignContent $renderer,
    ): array {
        $beforeRecipient = function (Builder $query) use ($recipient): void {
            $query
                ->where('subscribers.email', '<', $recipient->email)
                ->orWhere(function (Builder $tie) use ($recipient): void {
                    $tie
                        ->where('subscribers.email', $recipient->email)
                        ->where('subscribers.id', '<', $recipient->id);
                });
        };
        $afterRecipient = function (Builder $query) use ($recipient): void {
            $query
                ->where('subscribers.email', '>', $recipient->email)
                ->orWhere(function (Builder $tie) use ($recipient): void {
                    $tie
                        ->where('subscribers.email', $recipient->email)
                        ->where('subscribers.id', '>', $recipient->id);
                });
        };

        $recipientOptions = array_values(
            (clone $recipientQuery)
                ->select(['subscribers.id', 'subscribers.uuid', 'subscribers.email', 'subscribers.first_name', 'subscribers.last_name'])
                ->when($search !== '', function (Builder $query) use ($search): void {
                    $this->whereAnyColumnContains($query, ['subscribers.first_name', 'subscribers.last_name', 'subscribers.email'], $search);
                })
                ->orderBy('subscribers.email')
                ->orderBy('subscribers.id')
                ->limit(25)
                ->get()
                ->map(fn (Subscriber $subscriber): array => $this->composePreviewRecipient($subscriber))
                ->all(),
        );

        $previousRecipientUuid = (clone $recipientQuery)
            ->where($beforeRecipient)
            ->orderByDesc('subscribers.email')
            ->orderByDesc('subscribers.id')
            ->value('subscribers.uuid');
        $nextRecipientUuid = (clone $recipientQuery)
            ->where($afterRecipient)
            ->orderBy('subscribers.email')
            ->orderBy('subscribers.id')
            ->value('subscribers.uuid');
        $mergeData = $renderer->mergeData($recipient, now());

        return [
            'recipient' => $this->composePreviewRecipient($recipient),
            'recipients' => $recipientOptions,
            'navigation' => [
                'previous' => is_string($previousRecipientUuid) ? $previousRecipientUuid : null,
                'next' => is_string($nextRecipientUuid) ? $nextRecipientUuid : null,
                'position' => (clone $recipientQuery)->where($beforeRecipient)->count() + 1,
            ],
            'subject' => $renderer->text($email->subject, $mergeData),
            'preheader' => filled($email->preheader)
                ? $renderer->text((string) $email->preheader, $mergeData)
                : null,
            'html' => $trackedHtml->preparePreviewHtml(
                $renderer->html($email->html ?? '', $mergeData),
                '#unsubscribe',
                '#web-view',
                $email->query_string,
                $trackedHtml->subscribeFormUrl($email) ?? '#subscribe',
            ),
        ];
    }

    /** @param BelongsToMany<Subscriber, Segment>|HasMany<Subscriber, Audience> $query */
    protected function limitToRecipientPreview(Relation $query, Team $team): void
    {
        $query
            ->select([
                'subscribers.id',
                'subscribers.uuid',
                'subscribers.audience_id',
                'subscribers.email',
            ])
            ->sendableFor($team)
            ->oldest('subscribers.id')
            ->limit(3);
    }

    /**
     * How many recipients each tab would show for the current search.
     *
     * @return array<string, int>
     */
    private function recipientFilterCounts(Email $email, string $search): array
    {
        $counts = [];

        foreach (['all', 'opened', 'clicked', 'retryable', 'failed', 'bounced', 'complained'] as $filter) {
            $counts[$filter] = $this->applyRecipientSearch(
                $this->applyRecipientFilter($email->deliveries()->getQuery(), $filter === 'all' ? null : $filter, $email->team),
                $search,
            )->count();
        }

        return $counts;
    }

    protected function resolveAudienceId(Team $team, ?string $uuid): ?int
    {
        if (blank($uuid)) {
            return null;
        }

        return $team->audiences()->where('uuid', $uuid)->value('id');
    }

    protected function resolveSegmentId(Team $team, ?string $uuid): ?int
    {
        if (blank($uuid)) {
            return null;
        }

        return Segment::query()
            ->where('uuid', $uuid)
            ->whereHas('audience', fn ($query) => $query->where('team_id', $team->id))
            ->value('id');
    }
}
