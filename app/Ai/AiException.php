<?php

namespace App\Ai;

use App\Support\UserError;
use Carbon\CarbonInterface;

/** No provider could answer. When they are only resting, $retryAt says when to try again. */
class AiException extends UserError
{
    public function __construct(string $message, public readonly ?CarbonInterface $retryAt = null)
    {
        parent::__construct($message);
    }
}
