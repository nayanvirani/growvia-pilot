<?php

namespace App\Jobs;

use App\Agent\Agent;
use App\Models\AgentRun;

/** Runs one step of the agent on its own queue, so long setups never hold up syncs or e-mails. */
class RunAgent extends TenantJob
{
    public function __construct(int $recordId, int $tenantId)
    {
        parent::__construct($recordId, $tenantId);
        $this->onQueue('agent');
    }

    protected function process(): void
    {
        if ($run = AgentRun::find($this->recordId)) {
            app(Agent::class)->work($run);
        }
    }
}
