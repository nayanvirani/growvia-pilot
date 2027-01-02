<?php

namespace App\Ai;

use Closure;

readonly class AiRequest
{
    /**
     * @param  array  $schema  JSON schema the answer must match
     * @param  Closure(): array  $template  Rule-based answer used when no AI provider is set up
     * @param  bool  $personal  Contains details about people or buyers
     * @param  int  $credits  What the answer costs the customer
     */
    public function __construct(
        public string $task,
        public string $system,
        public string $prompt,
        public array $schema,
        public Closure $template,
        public bool $personal = false,
        public int $credits = 1,
    ) {}

    /** How hard the work is. It decides which provider goes first. */
    public function level(): string
    {
        return match ($this->task) {
            'automation', 'briefing', 'experiments', 'facts', 'meeting', 'better', 'review_topics' => 'simple', 'understand', 'research', 'goal', 'weekly_report', 'campaigns', 'week_plan', 'question', 'why', 'ideas' => 'plans', default => 'texts',
        };
    }
}
