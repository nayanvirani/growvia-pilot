<?php

namespace App\Growth;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Models\Meeting;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskAssigned;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Finds decisions, tasks and open questions in the notes of a meeting. Nothing counts before a person said yes to it. */
class Meetings
{
    public const KINDS = ['decision', 'task', 'question'];

    private const LETTERS = 20000;

    private const MOST = 25;

    public function __construct(private AiRouter $ai, private Prompts $prompts, private TenantContext $context, private Knowledge $knowledge) {}

    public function read(string $text, string $name, string $day, int $userId): Meeting
    {
        $text = trim(preg_replace('/[ \t]+/u', ' ', mb_scrub($text)));
        if (mb_strlen($text) < 20) {
            throw new UserError('There is too little text to read.');
        }
        if (mb_strlen($text) > self::LETTERS) {
            throw new UserError('These notes are too long. Read them in parts of at most '.number_format(self::LETTERS).' letters.');
        }
        $items = $this->ai->run($this->prompts->meeting($text, $day))->data['items'];
        $notes = self::plain($text);
        $found = [];
        foreach ($items as $i) {
            $quote = trim($i['quote'], " \t\n\r\0\x0B\"'“”„‘’");
            // Words that are not in the notes were made up, so the whole line is left out.
            if (! in_array($i['kind'], self::KINDS, true) || trim($i['text']) === '' || mb_strlen($quote) < 6 || ! str_contains($notes, self::plain($quote))) {
                continue;
            }
            $found[] = ['kind' => $i['kind'], 'text' => mb_substr(trim($i['text']), 0, 250), 'quote' => mb_substr($quote, 0, 300), 'who' => mb_substr(trim($i['person']), 0, 80) ?: null, 'due' => self::day($i['due']), 'state' => 'open'];
        }
        $meeting = Meeting::create(['user_id' => $userId, 'name' => $name, 'held_on' => $day, 'found' => array_slice($found, 0, self::MOST)]);
        Audit::log('meeting.read', $name);

        return $meeting;
    }

    /** yes, no, or “task” to turn an open question into one. @param array{text?: ?string, due?: ?string, user_id?: ?int} $with */
    public function answer(Meeting $meeting, int $line, string $answer, array $with, User $user): Meeting
    {
        $given = null;
        DB::transaction(function () use ($meeting, $line, $answer, $with, &$given) {
            Meeting::whereKey($meeting->id)->lockForUpdate()->first(['id']);
            $found = $meeting->refresh()->found;
            $f = $found[$line] ?? abort(404);
            if ($f['state'] !== 'open') {
                throw new UserError('This line was answered already.');
            }
            abort_if($answer === 'yes' && $f['kind'] === 'question', 422, 'Make a task of an open question, or leave it out.');
            $text = trim($with['text'] ?? '') ?: $f['text'];
            $source = mb_substr("{$meeting->name}, {$meeting->held_on->format('j M Y')}", 0, 200);
            if ($answer !== 'no' && $f['kind'] === 'decision' && $answer === 'yes') {
                $this->knowledge->save('other', $text, null, ['kind' => 'decision', 'source' => $source]);
            } elseif ($answer !== 'no') {
                $given = Task::create(['title' => $text, 'type' => 'meeting', 'details' => "From: {$source}\n“{$f['quote']}”", 'due_on' => $with['due'] ?? null, 'user_id' => $with['user_id'] ?? null])->refresh();
            }
            $found[$line] = ['text' => $text, 'state' => $answer === 'no' ? 'no' : 'yes'] + $f;
            $meeting->update(['found' => $found]);
        });
        if ($given) {
            TaskAssigned::tell($given, $user, $this->context->tenant());
        }

        return $meeting;
    }

    private static function plain(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace(['’', '‘', '“', '”'], ["'", "'", '"', '"'], mb_strtolower($text))));
    }

    private static function day(string $day): ?string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && abs(CarbonImmutable::parse($day)->diffInDays(now())) < 730 ? $day : null;
    }
}
