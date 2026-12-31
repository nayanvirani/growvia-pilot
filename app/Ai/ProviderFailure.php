<?php

namespace App\Ai;

use RuntimeException;

/** One provider failed. The type decides how long it rests before it is tried again. */
class ProviderFailure extends RuntimeException
{
    /** @param 'minute'|'limit'|'credit'|'auth'|'outage'|'answer' $type */
    public function __construct(string $message, public readonly string $type, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }

    public static function fromStatus(int $status, string $detail, ?int $retryAfter = null): self
    {
        $spent = (bool) preg_match('/insufficient|credit|billing|payment|balance/i', $detail);
        $daily = (bool) preg_match('/per ?day|daily|quota|monthly|per ?month|requests per day|\bRPD\b/i', $detail);
        $type = match (true) {
            $status === 401 => 'auth',
            $status === 402, $spent && in_array($status, [400, 403, 429], true) => 'credit',
            $status === 403 => 'auth',
            // A long wait or an explicit daily quota means today is over; otherwise it is a per-minute limit.
            $status === 429 => ($daily && ($retryAfter === null || $retryAfter > 600)) || $retryAfter > 3600 ? 'limit' : 'minute',
            $status >= 500, $status === 408 => 'outage',
            default => 'answer',
        };

        return new self("HTTP {$status}: ".mb_substr($detail, 0, 400), $type, $retryAfter);
    }
}
