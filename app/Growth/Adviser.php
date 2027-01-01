<?php

namespace App\Growth;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Models\Question;
use App\Support\Audit;
use App\Tenancy\TenantContext;

/** Answers questions about the shop from its own figures. */
class Adviser
{
    public function __construct(private TenantContext $context, private AiRouter $ai, private Prompts $prompts) {}

    public function ask(string $question): Question
    {
        $figures = Figures::all($this->context->tenant());
        $d = $this->ai->run($this->prompts->question($question, $figures))->data;
        $answer = ['short' => $d['short'], 'text' => $d['text'], 'rows' => array_slice($d['rows'], 0, 8), 'known' => $d['known'], 'estimate' => $d['estimate'], 'missing' => array_slice($d['missing'], 0, 4), 'source' => $d['source']];
        $written = implode(' ', [$d['short'], $d['text'], $d['known'], $d['estimate'], ...array_map(fn ($r) => "{$r['label']} {$r['value']}", $answer['rows'])]);

        return Question::create(['user_id' => Audit::userId(), 'question' => $question, 'answer' => $answer + ['unsure' => Numbers::unknown($written, [$figures, $question]), 'connect' => Figures::missing(), 'read_at' => now()->toIso8601String()]]);
    }
}
