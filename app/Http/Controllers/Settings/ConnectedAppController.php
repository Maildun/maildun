<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\OAuthGrants;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The apps a person has let act as them through OAuth, and the way to take
 * that access back without resetting their password.
 */
class ConnectedAppController extends Controller
{
    /**
     * Show the apps that can still act as the user.
     */
    public function index(Request $request, OAuthGrants $grants): Response
    {
        return Inertia::render('settings/connected-apps', [
            'apps' => $grants->connectedApps($request->user())
                ->map(fn (array $app): array => [
                    'id' => $app['id'],
                    'name' => $app['name'],
                    'scopes' => $app['scopes'],
                    'last_renewed_at_diff' => $app['last_renewed_at']?->diffForHumans(),
                ])
                ->all(),
        ]);
    }

    /**
     * Disconnect an app from the user's account.
     *
     * The client comes off the user's own grants: one they never connected,
     * or that does not exist, is the same 404.
     */
    public function destroy(Request $request, string $client, OAuthGrants $grants): RedirectResponse
    {
        $user = $request->user();

        abort_unless($grants->isConnected($user, $client), 404);

        $grants->revoke($user, $client);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('App disconnected.')]);

        return to_route('connected-apps.index');
    }
}
