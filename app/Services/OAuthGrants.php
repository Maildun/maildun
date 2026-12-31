<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;

/**
 * The access a person has handed to OAuth clients: MCP clients such as
 * ChatGPT or Cursor.
 *
 * A grant is an access token and the refresh token that renews it. Passport
 * issues a new pair on every refresh, so one app shows up as several rows over
 * time; here they are read and revoked per client, which is what the person
 * thinks of as one connected app.
 */
final class OAuthGrants
{
    /**
     * The apps that can still act as the user, most recently renewed first.
     *
     * An app counts while it holds an access token that has not expired, or a
     * refresh token that can still get it a new one.
     *
     * @return Collection<int, array{id: string, name: string, scopes: list<string>, last_renewed_at: CarbonImmutable|null}>
     */
    public function connectedApps(User $user): Collection
    {
        return Passport::token()->newQuery()
            ->with('client')
            ->where('user_id', $user->getKey())
            ->where('revoked', false)
            ->where(fn (Builder $query) => $query
                ->where('expires_at', '>', now())
                ->orWhereHas('refreshToken', fn (Builder $query) => $query
                    ->where('revoked', false)
                    ->where('expires_at', '>', now())))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Token $token): bool => $token->client !== null && ! $token->client->revoked)
            ->groupBy('client_id')
            ->map(fn (Collection $tokens, string $clientId): array => [
                'id' => $clientId,
                'name' => (string) $tokens->first()->client->name,
                'scopes' => $this->scopeNames($tokens),
                'last_renewed_at' => $tokens->first()->created_at,
            ])
            ->values();
    }

    /**
     * The distinct scopes the app's live tokens carry between them.
     *
     * @param  Collection<int, Token>  $tokens
     * @return list<string>
     */
    private function scopeNames(Collection $tokens): array
    {
        $names = [];

        foreach ($tokens as $token) {
            foreach ($token->scopes ?? [] as $scope) {
                if (is_string($scope)) {
                    $names[$scope] = true;
                }
            }
        }

        ksort($names);

        return array_keys($names);
    }

    /**
     * Determine whether the app can still act as the user.
     */
    public function isConnected(User $user, string $clientId): bool
    {
        return $this->connectedApps($user)->contains('id', $clientId);
    }

    /**
     * End the user's grants: every one of them, or only those of one app.
     *
     * Refresh tokens go with their access tokens, or the app would simply
     * renew itself, and so do authorization codes not yet exchanged.
     * Access tokens already revoked are included for the same reason: one may
     * still have a refresh token that works.
     */
    public function revoke(User $user, ?string $clientId = null): void
    {
        $forClient = fn (Builder $query) => $query->when(
            $clientId !== null,
            fn (Builder $query) => $query->where('client_id', $clientId),
        );

        $accessTokenIds = $forClient(Passport::token()->newQuery())
            ->where('user_id', $user->getKey())
            ->pluck('id');

        Passport::refreshToken()->newQuery()
            ->whereIn('access_token_id', $accessTokenIds)
            ->update(['revoked' => true]);

        Passport::token()->newQuery()
            ->whereKey($accessTokenIds)
            ->update(['revoked' => true]);

        $forClient(Passport::authCode()->newQuery())
            ->where('user_id', $user->getKey())
            ->update(['revoked' => true]);
    }
}
