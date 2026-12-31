<?php

namespace App\Jobs;

use App\Models\WorkflowRun;
use App\Workflows\WorkflowEngine;

class RunWorkflow extends TenantJob
{
    protected function process(): void
    {
        if ($record = WorkflowRun::find($this->recordId)) {
            app(WorkflowEngine::class)->run($record);
        }
    }

    protected function interrupted(): void
    {
        app(WorkflowEngine::class)->interrupted($this->recordId);
    }
}
