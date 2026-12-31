<?php

use App\Models\Audience;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Segment;
use App\Models\SubscribeForm;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Reloads the page asking only for the given props, as a filter or page change
 * does, and returns which of the watched SQL fragments the first visit and the
 * reload each ran a query for.
 *
 * @param  list<string>  $only
 * @param  list<string>  $watchedSql
 * @return array{visit: list<string>, reload: list<string>}
 */
function watchedSqlByVisit(Closure $visit, array $only, array $watchedSql): array
{
    $queries = ['visit' => new Collection, 'reload' => new Collection];
    $phase = 'visit';

    DB::listen(function (QueryExecuted $query) use (&$queries, &$phase): void {
        $queries[$phase]->push($query->sql);
    });

    /** @var TestResponse $response */
    $response = $visit();
    $response->assertOk()->assertInertia(function (Assert $page) use (&$phase, $only): void {
        $phase = 'reload';
        $page->reloadOnly($only);
    });

    return array_map(
        fn (Collection $sql): array => array_values(array_filter(
            $watchedSql,
            fn (string $fragment): bool => $sql->contains(fn (string $query): bool => str_contains($query, $fragment)),
        )),
        $queries,
    );
}

test('a filter or page change on the contact list does not load the company, audience and tag options', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    Contact::factory()->for($team)->create();

    $companyOptions = 'from "companies" where "companies"."team_id"';
    $audienceAndTagOptions = [
        'from "audiences" where "audiences"."team_id"',
        'from "tags" where "tags"."team_id"',
    ];

    $loaded = watchedSqlByVisit(
        fn () => $this->actingAs($user)->get(route('contacts.index', $team)),
        only: ['contacts', 'filters', 'selectedCompany'],
        watchedSql: [$companyOptions, ...$audienceAndTagOptions],
    );

    expect($loaded)->toBe(['visit' => $audienceAndTagOptions, 'reload' => []]);
});

test('a filter or page change on the subscriber list does not load the segments, forms, stats and tag options', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $audience = Audience::factory()->for($team)->create();
    $subscriber = Subscriber::factory()->for($audience)->create();
    Segment::factory()->for($audience)->create()->subscribers()->sync([$subscriber->id]);
    SubscribeForm::factory()->for($audience)->create();

    $restOfPage = [
        'from "segments"',
        'from "segment_subscriber"',
        'from "subscribe_forms"',
        'from "audience_subscriber_snapshots"',
        'from "tags" where "tags"."team_id"',
    ];

    $loaded = watchedSqlByVisit(
        fn () => $this->actingAs($user)->get(route('audiences.show', [$team, $audience])),
        only: ['subscribers', 'filters'],
        watchedSql: $restOfPage,
    );

    expect($loaded)->toBe(['visit' => $restOfPage, 'reload' => []]);
});

test('a filter or page change on a company\'s contacts does not load the audience and tag options', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $company = Company::factory()->for($team)->create();
    Contact::factory()->for($team)->for($company)->create();

    $optionLists = [
        'from "audiences" where "audiences"."team_id"',
        'from "tags" where "tags"."team_id"',
    ];

    $loaded = watchedSqlByVisit(
        fn () => $this->actingAs($user)->get(route('companies.show', [$team, $company])),
        only: ['company', 'filters'],
        watchedSql: $optionLists,
    );

    expect($loaded)->toBe(['visit' => $optionLists, 'reload' => []]);
});
