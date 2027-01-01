<?php

namespace App\Workflows;

use App\Models\Workflow;
use App\Models\WorkflowVersion;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/** What an automation did before. A change can wait as a draft while the version in use goes on. */
class Versions
{
    private const MOST = 20;

    private const PARTS = ['name', 'trigger', 'trigger_config', 'steps', 'daily_limit'];

    /** Puts new steps into use and remembers them under the next number. Runs on their way keep the steps they started with. */
    public static function use(Workflow $workflow, array $data): void
    {
        DB::transaction(function () use ($workflow, $data) {
            Workflow::whereKey($workflow->id)->lockForUpdate()->first(['id']);
            $workflow->refresh();
            if (! $workflow->version) {
                self::keep($workflow); // Made before there were versions.
            }
            $before = $workflow->only(self::PARTS);
            $workflow->fill($data + ['draft' => null]);
            $changed = $before != $workflow->only(self::PARTS); // Databases may reorder JSON keys, so the parts are compared by value.
            $workflow->save();
            if ($changed) {
                self::keep($workflow);
            }
        });
    }

    public static function keep(Workflow $workflow): void
    {
        $workflow->update(['version' => $number = $workflow->version + 1]);
        WorkflowVersion::create(['workflow_id' => $workflow->id, 'number' => $number, 'data' => $workflow->only(self::PARTS), 'user_id' => Audit::userId()]);
        WorkflowVersion::where('workflow_id', $workflow->id)->where('number', '<=', $number - self::MOST)->delete();
    }

    public static function draft(Workflow $workflow, array $data): void
    {
        $workflow->update(['draft' => array_intersect_key($data, array_flip(self::PARTS))]);
    }

    public static function of(Workflow $workflow): array
    {
        return WorkflowVersion::with('user:id,name')->where('workflow_id', $workflow->id)->latest('number')->get()
            ->map(fn ($v) => $v->only(['number', 'created_at']) + ['by' => $v->user?->name, 'in_use' => $v->number === $workflow->version])->all();
    }
}
