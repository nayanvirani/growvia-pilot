<?php

namespace App\Ai;

readonly class AiResult
{
    public function __construct(public array $data, public string $provider = 'Offline templates', public string $model = 'templates', public int $inputTokens = 0, public int $outputTokens = 0, public float $cost = 0.0) {}
}
