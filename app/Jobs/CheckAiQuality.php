<?php

namespace App\Jobs;

use App\Ai\Prompts;
use App\Ai\QualityCheck;
use App\Models\ProviderCheck;
use App\Models\ServiceProvider;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CheckAiQuality implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 1;

    public function __construct(public int $checkId)
    {
        $this->onQueue('agent'); // Slow, and e-mails should not wait for it.
    }

    public function handle(QualityCheck $quality): void
    {
        $check = ProviderCheck::findOrFail($this->checkId);
        $check->update($quality->run(ServiceProvider::findOrFail($check->service_provider_id)) + ['status' => 'done', 'prompt_version' => Prompts::version()]);
    }

    public function failed(): void
    {
        ProviderCheck::whereKey($this->checkId)->update(['status' => 'failed']);
    }
}
