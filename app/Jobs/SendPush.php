<?php

namespace App\Jobs;

use App\Models\Approval;
use App\Models\PushDevice;
use App\Platform\Features;
use App\Platform\Push;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Str;

/** Tells the phones of a workspace that something is new. */
class SendPush extends TenantJob implements ShouldBeUniqueUntilProcessing
{
    /** Nothing at night, in the time zone of the shop. */
    private const NIGHT = [21, 7];

    private string $unique;

    public int $uniqueFor = 3600;

    /** @param ?list<int> $only Phones that had to wait for the morning */
    public function __construct(int $tenantId, private string $kind, private ?string $message = null, private ?string $link = null, private ?array $only = null)
    {
        parent::__construct($tenantId, $tenantId);
        // Many requests within minutes become one message.
        $this->unique = $kind === 'approvals' ? "{$tenantId}:approvals:".($only ? 'morning' : 'now') : (string) Str::uuid();
    }

    public function uniqueId(): string
    {
        return $this->unique;
    }

    /** Cheap when nobody wants messages, because it is called for every notice. */
    public static function about(string $kind, ?string $message = null, ?string $link = null): void
    {
        $tenant = app(TenantContext::class)->tenant();
        if (! $tenant || ! PushDevice::exists() || ! Features::on('phone', $tenant)) {
            return;
        }
        $job = self::dispatch($tenant->id, $kind, $message, $link)->afterCommit();
        $kind === 'approvals' && $job->delay(now()->addMinutes(2));
    }

    protected function process(): void
    {
        $tenant = app(TenantContext::class)->tenant();
        $link = $this->link;
        $message = $this->message;
        if ($this->kind === 'approvals') {
            $open = Approval::open()->latest('id')->limit(100)->pluck('title');
            if ($open->isEmpty()) {
                return; // Somebody was faster.
            }
            [$message, $link] = [$open->count() === 1 ? "Waits for your yes: {$open[0]}" : "{$open->count()} things wait for your yes.", '/approvals/one'];
        }
        $people = ($this->kind === 'approvals' ? $tenant->reviewers() : $tenant->users())->pluck('users.id')->all();
        PushDevice::whereNotIn('user_id', $tenant->users()->pluck('users.id'))->delete(); // They left the team.
        $now = CarbonImmutable::now($tenant->timezone);
        $night = $now->hour >= self::NIGHT[0] || $now->hour < self::NIGHT[1];
        $wait = [];
        foreach (PushDevice::when($this->only, fn ($q) => $q->whereIn('id', $this->only))->get() as $d) {
            if (! in_array($this->kind, $d->kinds, true) || ! in_array($d->user_id, $people, true)) {
                continue;
            }
            if ($night && $d->quiet) {
                $wait[] = $d->id;

                continue;
            }
            $d->update(['message' => mb_substr($message, 0, 300), 'link' => $link, 'sent_at' => now()]);
            rescue(fn () => Push::knock($d)); // One phone that does not answer must not stop the others.
        }
        // Small news is old in the morning. The rest waits.
        if ($wait && $this->kind !== 'small') {
            $morning = ($now->hour >= self::NIGHT[0] ? $now->addDay() : $now)->setTime(self::NIGHT[1], random_int(0, 5));
            self::dispatch($tenant->id, $this->kind, $this->message, $this->link, $wait)->delay($morning->utc());
        }
    }
}
