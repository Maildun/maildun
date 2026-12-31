<?php

namespace App\Http\Controllers;

use App\Models\Email;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Turns the public share link of a campaign on, rotates it, or turns it off.
 *
 * The link is an unguessable token rather than a signed URL so it can be
 * revoked: creating it again replaces the token and breaks the old link.
 */
class EmailShareLinkController extends Controller
{
    public function store(Team $currentTeam, Email $email): RedirectResponse
    {
        Gate::authorize('update', $email);

        $email->forceFill(['share_token' => Str::random(40)])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Public link created.')]);

        return back();
    }

    public function destroy(Team $currentTeam, Email $email): RedirectResponse
    {
        Gate::authorize('update', $email);

        $email->forceFill(['share_token' => null])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Public link disabled.')]);

        return back();
    }
}
