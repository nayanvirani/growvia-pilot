<?php

namespace App\Jobs;

use App\Models\ContentItem;
use App\Studio\Films;

class MakeFilm extends TenantJob
{
    public function __construct(int $recordId, int $tenantId)
    {
        parent::__construct($recordId, $tenantId);
        $this->onQueue('agent'); // It takes minutes, and posts and e-mails should not wait for it.
    }

    protected function process(): void
    {
        if ($item = ContentItem::find($this->recordId)) {
            app(Films::class)->make($item);
        }
    }

    protected function interrupted(): void
    {
        if ($item = ContentItem::find($this->recordId)) {
            app(Films::class)->failed($item, 'The film was not ready in time. Try again later, or choose a shorter one.');
        }
    }
}
