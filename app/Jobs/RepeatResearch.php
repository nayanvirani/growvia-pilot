<?php

namespace App\Jobs;

use App\Agent\Specialists;
use App\Guard\Rules;
use App\Models\ResearchProject;
use App\Support\Audit;
use App\Support\UserError;

class RepeatResearch extends TenantJob
{
    protected function process(): void
    {
        if (! $project = ResearchProject::whereNotNull('repeat_at')->find($this->recordId)) {
            return;
        }
        if (app(Rules::class)->stopped() || app(Rules::class)->may('research') === 'never') {
            return;
        }
        try {
            app(Specialists::class)->again($project);
            $news = $project->changes['items'] ?? [];
            Audit::alert(($news ? 'Something changed in your market: ' : 'Your research was repeated: ').$project->title, 'info', "/research/{$project->id}");
        } catch (UserError $e) {
            Audit::alert("Your research could not be repeated: {$e->getMessage()}", 'warning', "/research/{$project->id}");
        }
    }
}
