<?php

namespace App\Ai;

use Closure;

readonly class AiRequest
{
    /**
     * @param  array  $schema  JSON schema the answer must match
     * @param  Closure(): array  $template  Rule-based answer used when no AI provider is set up
     * @param  bool  $personal  Contains details about people or buyers
     * @param  bool  $quality  Worth using a paid provider first when the platform allows it
     */
    public function __construct(
        public string $task,
        public string $system,
        public string $prompt,
        public array $schema,
        public Closure $template,
        public bool $personal = false,
        public bool $quality = false,
    ) {}
}
