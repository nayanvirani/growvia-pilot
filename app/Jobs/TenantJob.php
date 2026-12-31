<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Base for jobs that touch workspace data: always runs inside that workspace. */
abstract class TenantJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 1;

    public function __construct(public int $recordId, public int $tenantId) {}

    public function handle(TenantContext $context): void
    {
        $tenant = Tenant::with('plan')->find($this->tenantId);
        if ($tenant?->status === 'active') {
            $context->run($tenant, fn () => $this->process());
        }
    }

    /** The worker was stopped or took too long, so process() could not finish its own bookkeeping. */
    public function failed(?\Throwable $e): void
    {
        if ($tenant = Tenant::find($this->tenantId)) {
            app(TenantContext::class)->run($tenant, fn () => $this->interrupted());
        }
    }

    protected function interrupted(): void {}

    abstract protected function process(): void;
}
