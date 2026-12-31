<?php

use App\Models\Audience;
use App\Models\EmailAddressHealth;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('segment pages show how many members a campaign would reach', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $audience = Audience::factory()->for($team)->create();
    $members = collect([
        Subscriber::factory()->for($audience)->create(),
        Subscriber::factory()->for($audience)->pendingConfirmation()->create(),
        Subscriber::factory()->for($audience)->unsubscribed()->create(),
        Subscriber::factory()->for($audience)->create(['email' => 'bounced@example.com']),
    ]);
    EmailAddressHealth::factory()->for($team)->suppressed()->create(['email' => 'bounced@example.com']);
    $segment = Segment::factory()->for($audience)->create();
    $segment->subscribers()->sync($members->pluck('id')->all());

    $this->actingAs($user)
        ->get(route('audiences.segments.show', [$team, $audience, $segment]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('subscribers.total', 4)
            ->where('segment.sendable_count', 1));

    $this->actingAs($user)
        ->get(route('audiences.show', [$team, $audience]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('segments.0.subscribers_count', 4)
            ->where('segments.0.sendable_count', 1));
});

test('an audience lists each segment with its own member and sendable counts', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $audience = Audience::factory()->for($team)->create();
    $active = Subscriber::factory()->for($audience)->count(2)->create();
    $unsubscribed = Subscriber::factory()->for($audience)->unsubscribed()->create();
    Segment::factory()->for($audience)->create(['name' => 'Everyone'])
        ->subscribers()->sync([...$active->modelKeys(), $unsubscribed->id]);
    Segment::factory()->for($audience)->create(['name' => 'Lapsed'])
        ->subscribers()->sync([$unsubscribed->id]);
    Segment::factory()->for($audience)->create(['name' => 'Empty']);

    $segments = $this->actingAs($user)
        ->get(route('audiences.show', [$team, $audience]))
        ->assertOk()
        ->inertiaProps('segments');

    expect(collect($segments)->mapWithKeys(fn (array $segment): array => [
        $segment['name'] => [$segment['subscribers_count'], $segment['sendable_count']],
    ])->sortKeys()->all())->toBe([
        'Empty' => [0, 0],
        'Everyone' => [3, 2],
        'Lapsed' => [1, 0],
    ]);
});
