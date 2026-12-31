<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Scopes every query to the active workspace. Queries without one throw,
 * so a forgotten middleware fails closed instead of leaking rows.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', fn (Builder $query) => $query->where($query->getModel()->getTable().'.tenant_id', app(TenantContext::class)->id()));
        static::creating(function ($model) {
            $id = app(TenantContext::class)->id();
            if ($model->tenant_id !== null && (int) $model->tenant_id !== $id) {
                throw new LogicException('Cross-tenant write blocked.');
            }
            $model->tenant_id = $id;
        });
        static::updating(function ($model) {
            if ($model->isDirty('tenant_id')) {
                throw new LogicException('tenant_id is immutable.');
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** For schedulers and webhooks that must look rows up before a workspace is known. */
    public static function acrossTenants(): Builder
    {
        return static::query()->withoutGlobalScope('tenant');
    }
}
