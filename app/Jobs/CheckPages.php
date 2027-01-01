<?php

namespace App\Jobs;

use App\Market\PageChecker;

/** Reads the pages of the own shop, a part at a time. */
class CheckPages extends TenantJob
{
    protected function process(): void
    {
        $started = now();
        if (app(PageChecker::class)->work(fn () => $this->timeUp($started))) {
            self::dispatch(0, $this->tenantId);
        }
    }

    protected function interrupted(): void
    {
        app(PageChecker::class)->interrupted();
    }
}
