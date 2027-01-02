<?php

namespace App\Jobs;

use App\Ai\AiException;
use App\Billing\LimitReached;
use App\Models\Report;
use App\Notifications\WeeklyReport;
use App\Reports\Metrics;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Notification;

/** Hundreds of reports are due at the same minute and each asks an AI provider, so they wait behind all other work. */
class SendWeeklyReport extends TenantJob
{
    public int $tries = 4;

    /** Not in the constructor's list, so that reports already waiting in line still work. */
    public bool $month = false;

    public function __construct(int $tenantId, bool $month = false)
    {
        $this->month = $month;
        parent::__construct($tenantId, $tenantId);
        $this->onQueue('slow');
    }

    protected function process(): void
    {
        $tenant = app(TenantContext::class)->tenant();
        try {
            $report = $this->report();
        } catch (AiException $e) {
            // A report that comes days late is of no use, so it is then written without AI.
            if ($e->retryAt?->lt(now()->addHours(12)) && $this->attempts() < $this->tries) {
                $this->release(max(60, (int) now()->diffInSeconds($e->retryAt)));

                return;
            }
            $report = $this->report(simple: true);
        } catch (LimitReached) {
            $report = $this->report(simple: true); // The figures cost no credits.
        }
        Notification::send($tenant->managers()->get(), (new WeeklyReport($tenant->name, $report->summary, $this->month))->brandedFor($tenant));
    }

    private function report(bool $simple = false): Report
    {
        return $this->month ? app(Metrics::class)->monthly($simple) : app(Metrics::class)->weekly($simple);
    }
}
