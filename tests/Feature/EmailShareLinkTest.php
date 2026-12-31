<?php

use App\Enums\EmailStatus;
use App\Enums\TeamRole;
use App\Models\Audience;
use App\Models\Email;
use App\Models\Subscriber;
use App\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('a campaign manager can create a public link that shows the draft with sample data', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $audience = Audience::factory()->for($team)->create();
    Subscriber::factory()->for($audience)->create(['email' => 'ada@example.com', 'first_name' => 'Ada']);
    $email = Email::factory()->for($team)->create([
        'audience_id' => $audience->id,
        'html' => '<html><body><p>Hello {{ first_name }}</p><a href="{{ unsubscribe_url }}">Bye</a></body></html>',
    ]);

    $this->actingAs($user)
        ->post(route('emails.share-link.store', [$team, $email]))
        ->assertRedirect();

    $email->refresh();
    expect($email->share_token)->toHaveLength(40);

    $shareUrl = route('public.web_view.shared', $email->share_token);

    $this->actingAs($user)
        ->get(route('emails.preview-and-send', [$team, $email]))
        ->assertInertia(fn (Assert $page) => $page->where('campaign.share_url', $shareUrl));

    auth()->logout();

    $this->get($shareUrl)
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSee('Hello Sample')
        ->assertSee(route('public.unsubscribe.test'), false)
        ->assertDontSee('Ada');
});

test('resetting or disabling the public link breaks the old one', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $email = Email::factory()->for($team)->create(['share_token' => 'old-token']);

    $this->get(route('public.web_view.shared', 'old-token'))->assertOk();

    $this->actingAs($user)->post(route('emails.share-link.store', [$team, $email]));

    $this->get(route('public.web_view.shared', 'old-token'))->assertNotFound();
    $this->get(route('public.web_view.shared', $email->refresh()->share_token))->assertOk();

    $this->actingAs($user)->delete(route('emails.share-link.destroy', [$team, $email]));

    expect($email->refresh()->share_token)->toBeNull();
});

test('a deleted campaign no longer answers its public link', function () {
    $email = Email::factory()->create(['share_token' => 'deleted-token']);
    $email->delete();

    $this->get(route('public.web_view.shared', 'deleted-token'))->assertNotFound();
});

test('members without campaign access cannot manage the public link', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);
    assignViewerRole($team, $member);
    $email = Email::factory()->for($team)->create(['share_token' => 'kept-token']);

    $this->actingAs($member)
        ->post(route('emails.share-link.store', [$team, $email]))
        ->assertForbidden();
    $this->actingAs($member)
        ->delete(route('emails.share-link.destroy', [$team, $email]))
        ->assertForbidden();

    expect($email->refresh()->share_token)->toBe('kept-token');
});

test('a deleted workspace no longer answers its public links', function () {
    $email = Email::factory()->create(['share_token' => 'workspace-token']);
    $email->team->delete();

    $this->get(route('public.web_view.shared', 'workspace-token'))->assertNotFound();
});

test('a duplicated campaign starts without a public link', function () {
    $user = User::factory()->create();
    $email = Email::factory()->for($user->currentTeam)->create(['share_token' => 'shared-token']);

    $this->actingAs($user)->post(route('emails.duplicate', [$user->currentTeam, $email]))->assertRedirect();

    expect(Email::query()->whereKeyNot($email->id)->sole()->share_token)->toBeNull();
});

test('the public link of a sent campaign can be seen and disabled from its report', function (string $page) {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $email = Email::factory()->for($team)->create([
        'share_token' => 'sent-token',
        'status' => EmailStatus::Sent,
        'sent_at' => now(),
    ]);
    $report = route($page, [$team, $email]);

    $this->actingAs($user)
        ->get($report)
        ->assertInertia(fn (Assert $page) => $page
            ->where('campaign.share_url', route('public.web_view.shared', 'sent-token')));

    $this->actingAs($user)
        ->from($report)
        ->delete(route('emails.share-link.destroy', [$team, $email]))
        ->assertRedirect($report);

    $this->get($report)->assertInertia(fn (Assert $page) => $page->where('campaign.share_url', null));
    $this->get(route('public.web_view.shared', 'sent-token'))->assertNotFound();
})->with(['emails.show', 'emails.recipients', 'emails.links', 'emails.preview']);

test('the report hides the public link from members who cannot manage the campaign', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);
    assignViewerRole($team, $member);
    $email = Email::factory()->for($team)->create([
        'share_token' => 'sent-token',
        'status' => EmailStatus::Sent,
        'sent_at' => now(),
    ]);

    $this->actingAs($member)
        ->get(route('emails.show', [$team, $email]))
        ->assertInertia(fn (Assert $page) => $page->where('campaign.share_url', null));
});
