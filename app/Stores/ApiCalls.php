<?php

namespace App\Stores;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Shared HTTP and token handling for providers with fixed API addresses. */
trait ApiCalls
{
    /** @param Closure(PendingRequest): Response $call */
    private function call(string $provider, Closure $call): array
    {
        try {
            $response = $call(Http::timeout(30)->connectTimeout(8)->acceptJson()->withoutRedirecting());
        } catch (ConnectionException) {
            throw new ConnectorException("{$provider} did not respond.", 'retryable');
        }
        if (! $response->successful()) {
            $detail = $response->json('error.details.0.errors.0.message') ?? $response->json('error.error_user_msg') ?? $response->json('error.message') ?? $response->json('error_description') ?? $response->json('message') ?? $response->json('detail') ?? $response->json('error');
            $error = ConnectorException::fromResponse($provider, $response);
            throw is_string($detail) && $error->type !== 'revoked' ? new ConnectorException($error->getMessage().' '.mb_substr($detail, 0, 200), $error->type, $error->retryAfter) : $error;
        }

        return $response->json() ?? [];
    }

    /**
     * A usable access token. Refresh tokens can be single use, so only one process may refresh.
     *
     * @param  Closure(string): array  $refresh  Receives the refresh token, returns credentials and expires_at
     */
    private function token(Model $connection, Closure $refresh): string
    {
        $fresh = fn () => ! $connection->expires_at || $connection->expires_at->gt(now()->addMinutes(5));
        if ($fresh()) {
            return $connection->credentials['access_token'];
        }

        return Cache::lock('token-refresh:'.$connection->getTable().":{$connection->id}", 60)->block(45, function () use ($connection, $refresh, $fresh) {
            $connection->refresh();
            if (! $fresh()) {
                $old = $connection->credentials;
                if (empty($old['refresh_token'])) {
                    throw new ConnectorException('The connection has expired. Connect it again.', 'revoked');
                }
                try {
                    $new = $refresh($old['refresh_token']);
                } catch (ConnectorException $e) {
                    throw $e->shouldRetry() ? $e : new ConnectorException('The connection has expired. Connect it again.', 'revoked');
                }
                $connection->update(['credentials' => array_merge($old, array_filter($new['credentials'])), 'expires_at' => $new['expires_at']]);
            }

            return $connection->credentials['access_token'];
        });
    }

    /** @return array{credentials: array, expires_at: mixed, scopes?: list<string>} */
    private function tokens(array $json): array
    {
        if (empty($json['access_token'])) {
            throw new ConnectorException('The provider did not return an access token. Try again.', 'validation');
        }

        return ['credentials' => ['access_token' => $json['access_token'], 'refresh_token' => $json['refresh_token'] ?? null], 'expires_at' => ! empty($json['expires_in']) ? now()->addSeconds((int) $json['expires_in']) : null]
            + (is_string($json['scope'] ?? null) ? ['scopes' => preg_split('/[\s,]+/', $json['scope'], -1, PREG_SPLIT_NO_EMPTY)] : []);
    }
}
