<?php

namespace App\Jobs;

use App\Approvals\Approvals;
use App\Models\Approval;

class ExecuteApproval extends TenantJob
{
    protected function process(): void
    {
        if ($record = Approval::find($this->recordId)) {
            app(Approvals::class)->execute($record);
        }
    }

    protected function interrupted(): void
    {
        app(Approvals::class)->interrupted($this->recordId);
    }
}
