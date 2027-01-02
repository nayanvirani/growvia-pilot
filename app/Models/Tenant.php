<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    protected function casts(): array
    {
        return ['profile' => 'array', 'branding' => 'array', 'agent' => 'array', 'pricing' => 'array', 'outlook' => 'array', 'progress' => 'array', 'unusual' => 'array', 'features' => 'array', 'goals' => 'array', 'last_month_on' => 'date', 'monthly_report' => 'boolean', 'sells' => 'array', 'lead_weights' => 'array', 'page_check' => 'array', 'ads' => 'array', 'stopped_at' => 'datetime', 'script_seen_at' => 'datetime', 'weekly_report' => 'boolean', 'daily_brief_mail' => 'boolean', 'briefing' => 'array', 'approval_reminder' => 'boolean', 'approvals_reminded_at' => 'datetime', 'last_report_on' => 'date', 'agent_next_at' => 'datetime', 'onboarded_at' => 'datetime'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** The agency this client workspace belongs to. */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function clients(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** The workspace that pays: the agency, or this one. */
    public function root(): self
    {
        return $this->parent_id ? $this->loadMissing('parent')->parent : $this;
    }

    /** The agency's own name and logo, shown in its client workspaces when the plan includes it. */
    public function brand(): ?array
    {
        if (! $this->parent_id) {
            return null;
        }
        $agency = $this->root()->loadMissing('plan');

        return ($agency->plan->limits['white_label'] ?? 0) && ! empty($agency->branding['name']) ? $agency->branding : null;
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->using(Membership::class)->withPivot('role', 'credit_limit', 'spend_limit', 'spend_currency', 'abilities')->withTimestamps();
    }

    /** People who decide: they get reports, notices and approval requests. */
    public function managers(): BelongsToMany
    {
        return $this->users()->wherePivotIn('role', ['owner', 'admin']);
    }

    /** Everybody who may approve. */
    public function reviewers(): BelongsToMany
    {
        return $this->users()->where(fn ($q) => $q->where('tenant_user.role', 'owner')
            ->orWhere(fn ($w) => $w->whereNull('tenant_user.abilities')->whereIn('tenant_user.role', ['admin', 'approver']))->orWhereJsonContains('tenant_user.abilities', 'approvals.review'));
    }
}
