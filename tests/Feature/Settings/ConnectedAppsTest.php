<?php

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\Passport;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

function oauthClient(string $name): string
{
    $id = (string) Str::uuid();

    DB::table('oauth_clients')->insert([
        'id' => $id,
        'name' => $name,
        'redirect_uris' => json_encode(['https://chatgpt.com/connector/oauth/callback']),
        'grant_types' => json_encode(['authorization_code', 'refresh_token']),
        'revoked' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

/**
 * A grant as Passport stores it: an access token and the refresh token that
 * renews it.
 *
 * @param  array<string, mixed>  $token
 * @param  array<string, mixed>  $refreshToken
 * @return array{token: Token, refreshToken: RefreshToken}
 */
function connectApp(User $user, string $clientId, array $token = [], array $refreshToken = []): array
{
    $accessToken = Passport::token()->forceFill([
        'id' => Str::random(80),
        'user_id' => $user->id,
        'client_id' => $clientId,
        'scopes' => ['mcp:use'],
        'revoked' => false,
        'expires_at' => now()->addHour(),
        ...$token,
    ]);
    $accessToken->save();

    $refresh = Passport::refreshToken()->forceFill([
        'id' => Str::random(80),
        'access_token_id' => $accessToken->id,
        'revoked' => false,
        'expires_at' => now()->addDays(30),
        ...$refreshToken,
    ]);
    $refresh->save();

    return ['token' => $accessToken, 'refreshToken' => $refresh];
}

test('the connected apps page lists each app once with what it can do and when it last renewed', function () {
    Carbon::setTestNow('2026-11-26 12:00:00');

    $user = User::factory()->create();
    $chatGpt = oauthClient('ChatGPT');
    $cursor = oauthClient('Cursor');

    connectApp($user, $chatGpt, ['created_at' => now()->subDays(3)]);
    connectApp($user, $chatGpt, ['created_at' => now()->subHours(2)]);
    connectApp($user, $cursor, [
        'created_at' => now()->subDay(),
    ]);

    $this->actingAs($user)
        ->get(route('connected-apps.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/connected-apps')
            ->has('apps', 2)
            ->where('apps.0', [
                'id' => $chatGpt,
                'name' => 'ChatGPT',
                'scopes' => ['mcp:use'],
                'last_renewed_at_diff' => '2 hours ago',
            ])
            ->where('apps.1.id', $cursor)
            ->where('apps.1.name', 'Cursor')
            ->where('apps.1.scopes', ['mcp:use'])
            ->where('apps.1.last_renewed_at_diff', '1 day ago'));
});

test('an app whose access token expired still counts while it can renew itself', function () {
    $user = User::factory()->create();
    $client = oauthClient('Cursor');

    connectApp($user, $client, ['expires_at' => now()->subMinute()]);

    $this->actingAs($user)
        ->get(route('connected-apps.index'))
        ->assertInertia(fn (Assert $page) => $page->where('apps.0.id', $client));
});

test('an app that can no longer act as the user is not listed', function (array $token, array $refreshToken) {
    $user = User::factory()->create();

    connectApp($user, oauthClient('Old app'), $token, $refreshToken);

    $this->actingAs($user)
        ->get(route('connected-apps.index'))
        ->assertInertia(fn (Assert $page) => $page->where('apps', []));
})->with([
    'a revoked grant' => [['revoked' => true], ['revoked' => true]],
    'an expired grant' => [['expires_at' => now()->subHour()], ['expires_at' => now()->subMinute()]],
    'an expired token whose refresh token was revoked' => [['expires_at' => now()->subHour()], ['revoked' => true]],
]);

test('a client that was itself revoked is not listed', function () {
    $user = User::factory()->create();
    $client = oauthClient('Retired app');
    connectApp($user, $client);

    DB::table('oauth_clients')->where('id', $client)->update(['revoked' => true]);

    $this->actingAs($user)
        ->get(route('connected-apps.index'))
        ->assertInertia(fn (Assert $page) => $page->where('apps', []));
});

test('another account\'s apps are not listed', function () {
    connectApp(User::factory()->create(), oauthClient('ChatGPT'));

    $this->actingAs(User::factory()->create())
        ->get(route('connected-apps.index'))
        ->assertInertia(fn (Assert $page) => $page->where('apps', []));
});

test('disconnecting an app ends every grant it holds for the user and nothing else', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $chatGpt = oauthClient('ChatGPT');
    $cursor = oauthClient('Cursor');

    $current = connectApp($user, $chatGpt);
    $renewable = connectApp($user, $chatGpt, ['expires_at' => now()->subMinute()]);
    $otherApp = connectApp($user, $cursor);
    $otherUser = connectApp($other, $chatGpt);

    $authCode = Passport::authCode()->forceFill([
        'id' => Str::random(80),
        'user_id' => $user->id,
        'client_id' => $chatGpt,
        'scopes' => json_encode(['mcp:use']),
        'revoked' => false,
        'expires_at' => now()->addMinutes(10),
    ]);
    $authCode->save();

    $this->actingAs($user)
        ->delete(route('connected-apps.destroy', $chatGpt))
        ->assertRedirect(route('connected-apps.index'))
        ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'App disconnected.']);

    expect($current['token']->refresh()->revoked)->toBeTrue()
        ->and($current['refreshToken']->refresh()->revoked)->toBeTrue()
        ->and($renewable['token']->refresh()->revoked)->toBeTrue()
        ->and($renewable['refreshToken']->refresh()->revoked)->toBeTrue()
        ->and($authCode->refresh()->revoked)->toBeTrue()
        ->and($otherApp['token']->refresh()->revoked)->toBeFalse()
        ->and($otherApp['refreshToken']->refresh()->revoked)->toBeFalse()
        ->and($otherUser['token']->refresh()->revoked)->toBeFalse()
        ->and($otherUser['refreshToken']->refresh()->revoked)->toBeFalse();

    $this->get(route('connected-apps.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('apps', 1)
            ->where('apps.0.id', $cursor));
});

test('disconnecting an app the user never connected returns 404 and leaves its owner connected', function () {
    $client = oauthClient('ChatGPT');
    $owner = connectApp(User::factory()->create(), $client);

    $this->actingAs(User::factory()->create())
        ->delete(route('connected-apps.destroy', $client))
        ->assertNotFound();

    expect($owner['token']->refresh()->revoked)->toBeFalse();
});

test('disconnecting an app that does not exist returns 404', function () {
    $this->actingAs(User::factory()->create())
        ->delete(route('connected-apps.destroy', (string) Str::uuid()))
        ->assertNotFound();
});

test('connected apps are only open to a signed-in, verified account', function (string $method, string $route) {
    $client = oauthClient('ChatGPT');
    $parameters = $route === 'connected-apps.destroy' ? [$client] : [];

    $this->{$method}(route($route, $parameters))->assertRedirect(route('login'));

    $unverified = User::factory()->unverified()->create();
    $grant = connectApp($unverified, $client);

    $this->actingAs($unverified)
        ->{$method}(route($route, $parameters))
        ->assertRedirect(route('verification.notice'));

    expect($grant['token']->refresh()->revoked)->toBeFalse();
})->with([
    'the page' => ['get', 'connected-apps.index'],
    'disconnecting' => ['delete', 'connected-apps.destroy'],
]);
