<?php

namespace App\Http\Controllers;

use App\Actions\Audiences\BuildAudienceSubscriberStats;
use App\Actions\Audiences\BuildSegmentRuleOptions;
use App\Actions\Audiences\DeleteAudience;
use App\Concerns\SearchesText;
use App\Enums\SubscriberLanguage;
use App\Enums\SubscriberSource;
use App\Enums\TransactionalEmailStatus;
use App\Http\Requests\DeleteAudienceRequest;
use App\Http\Requests\SaveAudienceRequest;
use App\Models\Audience;
use App\Models\Contact;
use App\Models\Segment;
use App\Models\SubscribeForm;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AudienceController extends Controller
{
    use SearchesText;

    public function index(Request $request): Response
    {
        $team = $this->currentTeam($request);
        $filters = $this->indexFilters($request);

        $query = $team->audiences()
            ->withCount([
                'subscribers',
                'subscribers as subscribed_count' => fn ($query) => $query->optedIn(),
                'segments',
                'subscribeForms',
            ])
            ->when($filters['search'] !== '', function ($query) use ($filters): void {
                $this->whereAnyColumnContains($query, ['name', 'description'], $filters['search']);
            })
            ->when($filters['filter'] === 'active', fn ($query) => $query->whereHas(
                'subscribers',
                fn ($subscribers) => $subscribers->optedIn(),
            ))
            ->when($filters['filter'] === 'empty', fn ($query) => $query->whereDoesntHave(
                'subscribers',
                fn ($subscribers) => $subscribers->optedIn(),
            ))
            ->when($filters['filter'] === 'segments', fn ($query) => $query->has('segments'))
            ->when($filters['filter'] === 'forms', fn ($query) => $query->has('subscribeForms'));

        $query = match ($filters['sort']) {
            'oldest' => $query->oldest(),
            'subscribers' => $query->orderByDesc('subscribed_count')->latest(),
            default => $query->latest(),
        };

        $audiences = $query->paginate(12)->withQueryString();

        return Inertia::render('audiences/index', [
            'audiences' => $audiences->through(fn (Audience $audience) => [
                'uuid' => $audience->uuid,
                'name' => $audience->name,
                'description' => $audience->description,
                'avatar' => $audience->avatar,
                'subscribers_count' => $audience->subscribers_count,
                'subscribed_count' => $audience->subscribed_count,
                'segments_count' => $audience->segments_count,
                'forms_count' => $audience->subscribe_forms_count,
                'created_at' => $audience->created_at->toISOString(),
            ]),
            'filters' => $filters,
            // Only a list the filters emptied needs the separate check.
            'hasAudiences' => fn () => $audiences->total() > 0 || $team->audiences()->exists(),
            'canManage' => Gate::allows('create', [Audience::class, $team]),
        ]);
    }

    public function store(SaveAudienceRequest $request): RedirectResponse
    {
        $team = $this->currentTeam($request);
        Gate::authorize('create', [Audience::class, $team]);

        $audience = $team->audiences()->create($this->audienceAttributes($request, $team));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Audience created.')]);

        return to_route('audiences.show', ['current_team' => $team, 'audience' => $audience]);
    }

    public function show(
        Request $request,
        Team $currentTeam,
        Audience $audience,
        BuildAudienceSubscriberStats $buildSubscriberStats,
        BuildSegmentRuleOptions $buildSegmentRuleOptions,
    ): Response {
        Gate::authorize('view', $audience);

        $filters = $this->subscriberFilters($request);

        // Every list is a closure, so a partial reload runs only the queries
        // behind the props it asks for: the 30-second poll and a filter or
        // page change need the subscribers, not the segment and form counts.
        return Inertia::render('audiences/show', [
            'audience' => $this->audiencePayload($audience),
            'subscribers' => fn () => $this->subscriberPage($currentTeam, $audience, $filters),
            // Only the contact dialog needs these; it loads them when it opens.
            'companies' => Inertia::optional(fn () => $currentTeam->companies()->alphabetical()->get(['uuid', 'name'])),
            'tags' => fn () => $currentTeam->tags()->orderBy('name')->get(['uuid', 'name', 'color'])->map(fn (Tag $tag) => [
                'uuid' => $tag->uuid,
                'name' => $tag->name,
                'color' => $tag->color,
            ]),
            'subscriberStats' => fn () => $buildSubscriberStats->handle($audience),
            'segments' => fn () => $this->segmentSummaries($currentTeam, $audience),
            'forms' => fn () => $audience->subscribeForms()->withCount('subscribers')->latest()->get()->map(fn (SubscribeForm $form) => [
                'uuid' => $form->uuid,
                'name' => $form->name,
                'headline' => $form->headline,
                'published' => $form->isPublished(),
                'subscribers_count' => $form->subscribers_count,
                'public_url' => route('public.subscribe_forms.show', $form),
            ]),
            'segmentRuleOptions' => fn () => $buildSegmentRuleOptions->handle($audience),
            'languages' => SubscriberLanguage::options(),
            'subscriberLanguages' => fn () => $audience->languageOptions(),
            'filters' => $filters,
            'canManage' => Gate::allows('update', $audience),
            'canManageContacts' => Gate::allows('create', [Contact::class, $currentTeam]),
        ]);
    }

    /**
     * One page of the audience's members for the current filters.
     *
     * @param  array{search: string, status: string, source: string, language: string, tag: string}  $filters
     * @return LengthAwarePaginator<int, array{uuid: string, avatar: string, email: string, first_name: string|null, last_name: string|null, status: string, source: string, language: string|null, language_name: string|null, source_form: array{uuid: string, name: string}|null, tags: list<array{uuid: string, name: string, color: string|null}>, subscribed_at: string|null, pending_confirmation: bool}>
     */
    private function subscriberPage(Team $team, Audience $audience, array $filters): LengthAwarePaginator
    {
        // The tag's key, so the filter reads contact_tag alone instead of
        // joining contacts and tags for every member. An unknown tag stays
        // null and matches nobody.
        $tagId = $filters['tag'] !== 'all'
            ? $team->tags()->where('uuid', $filters['tag'])->value('id')
            : null;

        return $audience->subscribers()
            ->with(['subscribeForm:id,uuid,name,deleted_at', 'tags:id,uuid,name,color'])
            ->when($filters['search'] !== '', function ($query) use ($filters): void {
                $this->wherePersonContains($query, $filters['search']);
            })
            ->when($filters['status'] !== 'all', fn ($query) => $query->withMembershipStatus($filters['status']))
            ->when($filters['source'] !== 'all', fn ($query) => $query->where('source', $filters['source']))
            ->when($filters['language'] !== 'all', fn ($query) => $query->where('language', $filters['language']))
            ->when($filters['tag'] !== 'all', fn ($query) => $query->whereIn(
                'subscribers.contact_id',
                fn ($tagged) => $tagged->select('contact_id')->from('contact_tag')->where('tag_id', $tagId),
            ))
            ->latest()
            ->orderByDesc('subscribers.id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Subscriber $subscriber) => [
                'uuid' => $subscriber->uuid,
                'avatar' => $subscriber->avatar,
                'email' => $subscriber->email,
                'first_name' => $subscriber->first_name,
                'last_name' => $subscriber->last_name,
                'status' => $subscriber->status->value,
                'source' => $subscriber->source->value,
                'language' => $subscriber->language?->value,
                'language_name' => $subscriber->language?->label(),
                'source_form' => $subscriber->subscribeForm ? [
                    'uuid' => $subscriber->subscribeForm->uuid,
                    'name' => $subscriber->subscribeForm->name,
                ] : null,
                'tags' => array_values($subscriber->tags->map(fn (Tag $tag): array => [
                    'uuid' => $tag->uuid,
                    'name' => $tag->name,
                    'color' => $tag->color,
                ])->all()),
                'subscribed_at' => $subscriber->subscribed_at?->toISOString(),
                'pending_confirmation' => $subscriber->isPendingConfirmation() || $subscriber->isPendingResubscription(),
            ]);
    }

    /**
     * The audience's segments with their member and sendable counts. Sendable
     * matches what a campaign to the segment would reach.
     *
     * @return Collection<int, array{uuid: string, name: string, description: string|null, match_type: string, rules: list<array{field: string, operator: string, value: string, attribute?: string}>, subscribers_count: int, sendable_count: int}>
     */
    private function segmentSummaries(Team $team, Audience $audience): Collection
    {
        $segments = $audience->segments()->latest()->get();

        // Membership rows go when their subscriber does, so members are
        // counted on the pivot alone, with no join to subscribers.
        $memberCounts = DB::table('segment_subscriber')
            ->whereIn('segment_id', $segments->modelKeys())
            ->groupBy('segment_id')
            ->selectRaw('segment_id, count(*) as aggregate')
            ->pluck('aggregate', 'segment_id');

        // One grouped pass over every segment, rather than a join against
        // subscribers and the suppression lists for each segment in turn.
        $sendableCounts = Subscriber::query()
            ->sendableFor($team)
            ->join('segment_subscriber', 'segment_subscriber.subscriber_id', '=', 'subscribers.id')
            ->whereIn('segment_subscriber.segment_id', $segments->modelKeys())
            ->groupBy('segment_subscriber.segment_id')
            ->toBase()
            ->selectRaw('segment_subscriber.segment_id, count(*) as aggregate')
            ->pluck('aggregate', 'segment_id');

        return $segments->toBase()->map(fn (Segment $segment): array => [
            'uuid' => $segment->uuid,
            'name' => $segment->name,
            'description' => $segment->description,
            'match_type' => $segment->match_type->value,
            'rules' => $segment->rules,
            'subscribers_count' => (int) ($memberCounts[$segment->id] ?? 0),
            'sendable_count' => (int) ($sendableCounts[$segment->id] ?? 0),
        ]);
    }

    public function update(SaveAudienceRequest $request, Team $currentTeam, Audience $audience): RedirectResponse
    {
        Gate::authorize('update', $audience);
        $audience->update($this->audienceAttributes($request, $currentTeam, $audience));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Audience updated.')]);

        return back();
    }

    public function destroy(DeleteAudienceRequest $request, Team $currentTeam, Audience $audience, DeleteAudience $deleteAudience): RedirectResponse
    {
        $team = $audience->team;
        $pausedAutomations = $deleteAudience->handle($audience);

        Inertia::flash('toast', ['type' => 'success', 'message' => $pausedAutomations === []
            ? __('Audience deleted.')
            : __('Audience deleted. Paused the automations it triggered: :automations.', ['automations' => implode(', ', $pausedAutomations)])]);

        return to_route('audiences.index', ['current_team' => $team]);
    }

    /**
     * @return array{
     *     uuid: string,
     *     name: string,
     *     description: string|null,
     *     first_name_mode: string,
     *     last_name_mode: string,
     *     language_mode: string,
     *     allowed_languages: list<string>,
     *     default_language: string|null,
     *     double_opt_in: bool,
     *     double_opt_in_email_uuid: string|null,
     *     avatar: string,
     *     from_name: string|null,
     *     from_address: string|null,
     *     reply_to: string|null,
     *     notification_email: string|null,
     *     unsubscribed_url: string|null
     * }
     */
    private function audiencePayload(Audience $audience): array
    {
        return [
            'uuid' => $audience->uuid,
            'name' => $audience->name,
            'description' => $audience->description,
            'first_name_mode' => $audience->first_name_mode->value,
            'last_name_mode' => $audience->last_name_mode->value,
            'language_mode' => $audience->language_mode->value,
            'allowed_languages' => $audience->allowed_languages ?? [],
            'default_language' => $audience->default_language?->value,
            'double_opt_in' => $audience->double_opt_in,
            'double_opt_in_email_uuid' => $audience->doubleOptInEmail?->uuid,
            'avatar' => $audience->avatar,
            'from_name' => $audience->from_name,
            'from_address' => $audience->from_address,
            'reply_to' => $audience->reply_to,
            'notification_email' => $audience->notification_email,
            'unsubscribed_url' => $audience->unsubscribed_url,
        ];
    }

    /**
     * @return array{search: string, status: string, source: string, language: string, tag: string}
     */
    private function subscriberFilters(Request $request): array
    {
        $status = $request->string('status')->toString();
        $source = $request->string('source')->toString();

        return [
            'search' => $request->string('search')->trim()->toString(),
            'status' => in_array($status, Subscriber::MEMBERSHIP_STATUSES, true) ? $status : 'all',
            'source' => SubscriberSource::tryFrom($source)->value ?? 'all',
            'language' => SubscriberLanguage::tryFrom($request->string('language')->toString())->value ?? 'all',
            'tag' => Str::isUuid($request->string('tag')->toString()) ? Str::lower($request->string('tag')->toString()) : 'all',
        ];
    }

    /**
     * @return array{search: string, filter: string, sort: string}
     */
    private function indexFilters(Request $request): array
    {
        $filter = $request->string('filter')->toString();
        $sort = $request->string('sort')->toString();

        return [
            'search' => $request->string('search')->trim()->toString(),
            'filter' => in_array($filter, ['active', 'empty', 'segments', 'forms'], true)
                ? $filter
                : 'all',
            'sort' => in_array($sort, ['oldest', 'subscribers'], true)
                ? $sort
                : 'newest',
        ];
    }

    private function currentTeam(Request $request): Team
    {
        $team = $request->route('current_team');

        abort_unless($team instanceof Team, 404);

        return $team;
    }

    /** @return array<string, mixed> */
    private function audienceAttributes(
        SaveAudienceRequest $request,
        Team $team,
        ?Audience $audience = null,
    ): array {
        $attributes = $request->validated();

        if (array_key_exists('sender_uuid', $attributes)) {
            $senderUuid = $attributes['sender_uuid'];
            unset($attributes['sender_uuid']);

            if ($senderUuid === SaveAudienceRequest::WORKSPACE_DEFAULT_SENDER) {
                $attributes['from_name'] = null;
                $attributes['from_address'] = null;
                $attributes['reply_to'] = null;
            } else {
                $sender = $team->verifiedSenders()
                    ->where('uuid', $senderUuid)
                    ->firstOrFail();

                $attributes['from_name'] = $sender->name;
                $attributes['from_address'] = $sender->email;
                $attributes['reply_to'] = $sender->reply_to;
            }
        }

        if (array_key_exists('double_opt_in_email_uuid', $attributes)) {
            $attributes['double_opt_in_email_id'] = $attributes['double_opt_in_email_uuid'] === null
                ? null
                : $team->transactionalEmails()
                    ->where('uuid', $attributes['double_opt_in_email_uuid'])
                    ->where('status', TransactionalEmailStatus::Published->value)
                    ->value('id');

            unset($attributes['double_opt_in_email_uuid']);
        }

        if (array_key_exists('double_opt_in', $attributes) && ! $attributes['double_opt_in']) {
            $attributes['double_opt_in_email_id'] = null;
        }

        $doubleOptIn = $attributes['double_opt_in'] ?? $audience->double_opt_in ?? false;
        $doubleOptInEmailId = array_key_exists('double_opt_in_email_id', $attributes)
            ? $attributes['double_opt_in_email_id']
            : $audience?->double_opt_in_email_id;

        if ($doubleOptIn && $doubleOptInEmailId === null) {
            throw ValidationException::withMessages([
                'double_opt_in_email_uuid' => __('Choose a published confirmation email to use double opt-in.'),
            ]);
        }

        return $attributes;
    }
}
