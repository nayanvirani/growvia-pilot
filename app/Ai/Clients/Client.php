<?php

namespace App\Ai\Clients;

use App\Ai\AiRequest;
use App\Ai\AiResult;

interface Client
{
    /** Throws ProviderFailure when this provider cannot answer. */
    public function generate(AiRequest $request, string $name, array $config): AiResult;
}
