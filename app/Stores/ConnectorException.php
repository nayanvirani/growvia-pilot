<?php

namespace App\Stores;

use App\Support\UserError;
use Illuminate\Http\Client\Response;

/** A shop or channel refused or did not answer. The type decides whether trying again can help. */
class ConnectorException extends UserError
{
    public function __construct(string $message, public readonly string $type = 'retryable', public readonly int $retryAfter = 30)
    {
        parent::__construct($message);
    }

    public function shouldRetry(): bool
    {
        return in_array($this->type, ['retryable', 'rate_limit'], true);
    }

    public static function fromResponse(string $platform, Response $response): self
    {
        $status = $response->status();
        // Facebook reports most problems with a code of its own instead of the usual status.
        $code = $platform === 'Meta' ? (int) $response->json('error.code') : 0;
        [$type, $text] = match (true) {
            $status === 401 || in_array($code, [102, 190], true) => ['revoked', 'no longer accepts the connection. Connect it again'],
            $status === 403 => ['permission', 'denied access. Check the permissions you gave'],
            $status === 429 || in_array($code, [4, 17, 341], true) => ['rate_limit', 'asks us to slow down'],
            $status >= 500 => ['retryable', "is not available right now (error {$status})"],
            $status >= 300 && $status < 400 => ['validation', 'sends us to another address. Use the final shop address'],
            default => ['validation', "refused the request (error {$status})"],
        };

        return new self("{$platform} {$text}.", $type, max(5, min(900, (int) ($response->header('Retry-After') ?: 30))));
    }
}
