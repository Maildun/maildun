<?php

namespace App\Actions\Audiences;

use App\Actions\Emails\RecordEmailAddressHealth;
use App\Concerns\SearchesText;
use App\Enums\EmailAddressHealthStatus;
use App\Enums\SubscriberStatus;
use App\Models\Audience;
use App\Models\EmailAddressHealth;
use App\Models\Subscriber;
use App\Models\Team;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageAudienceHygiene
{
    use SearchesText;

    public function __construct(private RecordEmailAddressHealth $emailHealth) {}

    /** @return array{unconfirmed: int, inactive: int} */
    public function handle(Audience $audience): array
    {
        return [
            'unconfirmed' => $this->unconfirmedQuery($audience)->count(),
            'inactive' => $this->inactiveQuery($audience)->count(),
        ];
    }

    /**
     * Removes the unconfirmed members the user confirmed: those that matched
     * when the page counted them and have not changed since.
     */
    public function deleteUnconfirmed(Audience $audience, CarbonInterface $countedAt, int $confirmedCount): int
    {
        return $this->deleteConfirmedSet(
            $this->applyUnconfirmedCriteria($this->snapshotQuery($audience, $countedAt)),
            $confirmedCount,
        );
    }

    /**
     * Removes the inactive members the user confirmed. Campaigns sent after
     * the count do not make anyone newly inactive.
     */
    public function deleteInactive(Audience $audience, CarbonInterface $countedAt, int $confirmedCount): int
    {
        return $this->deleteConfirmedSet(
            $this->applyInactiveCriteria($this->snapshotQuery($audience, $countedAt), $countedAt),
            $confirmedCount,
        );
    }

    /**
     * @return list<array{
     *     uuid: string,
     *     name: string,
     *     avatar: string,
     *     subscribers_count: int,
     *     unconfirmed_count: int,
     *     inactive_count: int,
     *     undeliverable_count: int
     * }>
     */
    public function forTeam(Team $team): array
    {
        return array_values($team->audiences()
            ->select(['id', 'uuid', 'name'])
            ->withCount([
                'subscribers',
                'subscribers as unconfirmed_count' => fn (Builder $query): Builder => $this->applyUnconfirmedCriteria($query),
                'subscribers as inactive_count' => fn (Builder $query): Builder => $this->applyInactiveCriteria($query),
                'subscribers as undeliverable_count' => fn (Builder $query): Builder => $this->applyUndeliverableCriteria($query, $team),
            ])
            ->orderBy('name')
            ->get()
            ->map(fn (Audience $audience): array => [
                'uuid' => $audience->uuid,
                'name' => $audience->name,
                'avatar' => $audience->avatar,
                'subscribers_count' => (int) $audience->getAttribute('subscribers_count'),
                'unconfirmed_count' => (int) $audience->getAttribute('unconfirmed_count'),
                'inactive_count' => (int) $audience->getAttribute('inactive_count'),
                'undeliverable_count' => (int) $audience->getAttribute('undeliverable_count'),
            ])
            ->all());
    }

    /**
     * @return LengthAwarePaginator<int, covariant array{
     *     uuid: string,
     *     avatar: string,
     *     email: string,
     *     first_name: string|null,
     *     last_name: string|null,
     *     audience: array{uuid: string, name: string, avatar: string},
     *     created_at: string|null,
     *     last_sent_at: string|null,
     *     health_reason: string|null,
     *     health_detail: string|null,
     *     health_event_at: string|null
     * }>
     */
    public function paginateForTeam(
        Team $team,
        string $kind,
        string $audienceUuid,
        string $search,
    ): LengthAwarePaginator {
        $query = Subscriber::query()
            ->select([
                'id',
                'uuid',
                'audience_id',
                'email',
                'first_name',
                'last_name',
                'created_at',
            ])
            ->with('audience:id,uuid,name')
            ->withMax([
                'deliveries as last_sent_at' => fn (Builder $query): Builder => $query
                    ->whereNotNull('sent_at'),
            ], 'sent_at')
            ->addSelect([
                'health_reason' => EmailAddressHealth::query()
                    ->select('reason')
                    ->whereColumn('email_address_healths.email', 'subscribers.email')
                    ->where('email_address_healths.team_id', $team->id)
                    ->limit(1),
                'health_detail' => EmailAddressHealth::query()
                    ->select('detail')
                    ->whereColumn('email_address_healths.email', 'subscribers.email')
                    ->where('email_address_healths.team_id', $team->id)
                    ->limit(1),
                'health_event_at' => EmailAddressHealth::query()
                    ->select('suppressed_at')
                    ->whereColumn('email_address_healths.email', 'subscribers.email')
                    ->where('email_address_healths.team_id', $team->id)
                    ->limit(1),
            ])
            ->whereIn(
                'audience_id',
                $team->audiences()
                    ->when(
                        $audienceUuid !== 'all',
                        fn (Builder $query): Builder => $query->where('uuid', $audienceUuid),
                    )
                    ->select('id'),
            )
            ->when($search !== '', function (Builder $query) use ($search): void {
                $this->whereAnyColumnContains($query, ['email', 'first_name', 'last_name'], $search);
            });

        $query = match ($kind) {
            'inactive' => $this->applyInactiveCriteria($query),
            'undeliverable' => $this->applyUndeliverableCriteria($query, $team),
            default => $this->applyUnconfirmedCriteria($query),
        };

        return $query
            ->latest()
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Subscriber $subscriber) => $this->subscriberPayload($subscriber));
    }

    /** @param list<string> $subscriberUuids */
    public function deleteTeamUnconfirmed(Team $team, array $subscriberUuids): int
    {
        return $this->applyUnconfirmedCriteria(
            $this->teamSubscribersQuery($team, $subscriberUuids),
        )->delete();
    }

    /** @param list<string> $subscriberUuids */
    public function deleteTeamInactive(Team $team, array $subscriberUuids): int
    {
        return $this->applyInactiveCriteria(
            $this->teamSubscribersQuery($team, $subscriberUuids),
        )->delete();
    }

    /** @param list<string> $subscriberUuids */
    public function deleteTeamUndeliverable(Team $team, array $subscriberUuids): int
    {
        return $this->applyUndeliverableCriteria(
            $this->teamSubscribersQuery($team, $subscriberUuids),
            $team,
        )->delete();
    }

    /**
     * Lift the suppression of the selected undeliverable subscribers' addresses
     * where a run of temporary bounces caused it. Counts are of addresses, so
     * one address in two audiences counts once.
     *
     * @param  list<string>  $subscriberUuids
     * @return array{lifted: int, kept: int}
     */
    public function liftTeamSuppressions(Team $team, array $subscriberUuids): array
    {
        /** @var list<string> $emails */
        $emails = $this->applyUndeliverableCriteria(
            $this->teamSubscribersQuery($team, $subscriberUuids),
            $team,
        )->distinct()->pluck('email')->all();

        $lifted = $this->emailHealth->liftRepeatedBounceSuppressions($team, $emails);

        return [
            'lifted' => $lifted,
            'kept' => EmailAddressHealth::query()
                ->suppressedFor($team)
                ->whereIn('email', $emails)
                ->count(),
        ];
    }

    /**
     * The audience's members as of the count: joined by then and not changed
     * since, so later signups and edits are never swept in.
     *
     * @return Builder<Subscriber>
     */
    private function snapshotQuery(Audience $audience, CarbonInterface $countedAt): Builder
    {
        return Subscriber::query()
            ->whereBelongsTo($audience)
            ->where('subscribers.created_at', '<=', $countedAt)
            ->where('subscribers.updated_at', '<=', $countedAt);
    }

    /**
     * Deletes the set, refusing when it grew past what the user confirmed.
     *
     * @param  Builder<Subscriber>  $query
     */
    private function deleteConfirmedSet(Builder $query, int $confirmedCount): int
    {
        return DB::transaction(function () use ($query, $confirmedCount): int {
            if ((clone $query)->count() > $confirmedCount) {
                throw ValidationException::withMessages([
                    'count' => __('This list changed since you opened the page. Review the new count and try again.'),
                ]);
            }

            return $query->delete();
        });
    }

    /** @return Builder<Subscriber> */
    private function unconfirmedQuery(Audience $audience): Builder
    {
        return $this->applyUnconfirmedCriteria(
            Subscriber::query()->whereBelongsTo($audience),
        );
    }

    /** @return Builder<Subscriber> */
    private function inactiveQuery(Audience $audience): Builder
    {
        return $this->applyInactiveCriteria(
            Subscriber::query()->whereBelongsTo($audience),
        );
    }

    /**
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    private function applyUnconfirmedCriteria(Builder $query): Builder
    {
        return $query
            ->where('status', SubscriberStatus::Subscribed)
            ->whereNull('subscribed_at');
    }

    /**
     * Only campaigns that tracked opens count as a chance to engage, since
     * opens cannot be recorded for campaigns sent with open tracking off.
     * With $sentBy, only campaigns sent by then count.
     *
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    private function applyInactiveCriteria(Builder $query, ?CarbonInterface $sentBy = null): Builder
    {
        return $query
            ->where('status', SubscriberStatus::Subscribed)
            ->whereNotNull('subscribed_at')
            ->whereHas('deliveries', fn (Builder $query): Builder => $query
                ->whereNotNull('sent_at')
                ->when($sentBy !== null, fn (Builder $sentQuery): Builder => $sentQuery->where('sent_at', '<=', $sentBy))
                ->whereHas('email', fn (Builder $emailQuery): Builder => $emailQuery->where('track_opens', true)))
            ->whereDoesntHave('deliveries', fn (Builder $query): Builder => $query
                ->where(fn (Builder $engagementQuery): Builder => $engagementQuery
                    ->where('opens_count', '>', 0)
                    ->orWhere('clicks_count', '>', 0)));
    }

    /**
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    private function applyUndeliverableCriteria(Builder $query, Team $team): Builder
    {
        return $query->whereExists(function ($health) use ($team): void {
            $health->selectRaw('1')
                ->from((new EmailAddressHealth)->getTable())
                ->whereColumn('email_address_healths.email', 'subscribers.email')
                ->where('email_address_healths.team_id', $team->id)
                ->where('email_address_healths.status', EmailAddressHealthStatus::Suppressed->value);
        });
    }

    /**
     * @param  list<string>  $subscriberUuids
     * @return Builder<Subscriber>
     */
    private function teamSubscribersQuery(Team $team, array $subscriberUuids): Builder
    {
        return Subscriber::query()
            ->whereIn(
                'audience_id',
                $team->audiences()->select('id'),
            )
            ->whereIn('uuid', $subscriberUuids);
    }

    private function dateToIsoString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return Carbon::parse($value)->toISOString();
    }

    /**
     * @return array{
     *     uuid: string,
     *     avatar: string,
     *     email: string,
     *     first_name: string|null,
     *     last_name: string|null,
     *     audience: array{uuid: string, name: string, avatar: string},
     *     created_at: string|null,
     *     last_sent_at: string|null,
     *     health_reason: string|null,
     *     health_detail: string|null,
     *     health_event_at: string|null
     * }
     */
    private function subscriberPayload(Subscriber $subscriber): array
    {
        return [
            'uuid' => $subscriber->uuid,
            'avatar' => $subscriber->avatar,
            'email' => $subscriber->email,
            'first_name' => $subscriber->first_name,
            'last_name' => $subscriber->last_name,
            'audience' => [
                'uuid' => $subscriber->audience->uuid,
                'name' => $subscriber->audience->name,
                'avatar' => $subscriber->audience->avatar,
            ],
            'created_at' => $subscriber->created_at?->toISOString(),
            'last_sent_at' => $this->dateToIsoString($subscriber->getAttribute('last_sent_at')),
            'health_reason' => $subscriber->getAttribute('health_reason'),
            'health_detail' => $subscriber->getAttribute('health_detail'),
            'health_event_at' => $this->dateToIsoString($subscriber->getAttribute('health_event_at')),
        ];
    }
}
