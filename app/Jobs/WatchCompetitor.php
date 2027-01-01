<?php

namespace App\Jobs;

use App\Guard\Rules;
use App\Market\Competitors;
use App\Models\Competitor;
use App\Platform\Features;
use App\Support\Audit;
use App\Tenancy\TenantContext;

class WatchCompetitor extends TenantJob
{
    protected function process(): void
    {
        $shop = Competitor::find($this->recordId);
        if (! $shop || ! Features::on('watch', app(TenantContext::class)->tenant()) || app(Rules::class)->stopped() || app(Rules::class)->may('research') === 'never') {
            return;
        }
        if ($n = Audit::as('AI Agent', fn () => app(Competitors::class)->look($shop))) {
            Audit::alert("{$shop->name}: {$n} ".($n === 1 ? 'change' : 'changes').' since the last look.', 'info', '/research/shops');
        }
    }
}
