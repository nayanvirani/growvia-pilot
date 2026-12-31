<?php

namespace App\Tenancy;

use App\Models\BrandProfile;
use App\Models\Invitation;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Workspaces
{
    public function __construct(private TenantContext $context) {}

    public function create(User $user, string $name): Tenant
    {
        return DB::transaction(function () use ($user, $name) {
            $plan = Plan::where('slug', config('growvia.billing.trial_plan'))->first() ?? Plan::orderBy('sort')->firstOrFail();
            $tenant = Tenant::create(['name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)), 'plan_id' => $plan->id])->refresh();
            $tenant->users()->attach($user->id, ['role' => 'owner']);
            $this->context->run($tenant, function () use ($plan, $name) {
                $end = now()->startOfSecond()->addDays((int) config('growvia.billing.trial_days'));
                Subscription::create(['plan_id' => $plan->id, 'trial_plan_id' => $plan->id, 'period_start' => now(), 'period_end' => $end, 'trial_ends_at' => $end, 'next_change_at' => now()]);
                BrandProfile::create();
                Audit::log('workspace.created', $name);
            });

            return $tenant;
        });
    }

    public function accept(User $user, string $token): Tenant
    {
        return DB::transaction(function () use ($user, $token) {
            $invitation = Invitation::open()->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (! $invitation || mb_strtolower($invitation->email) !== mb_strtolower($user->email)) {
                throw ValidationException::withMessages(['email' => 'This invitation is not valid for this e-mail address.']);
            }
            $tenant = Tenant::findOrFail($invitation->tenant_id);
            $this->context->run($tenant, function () use ($tenant, $user, $invitation) {
                $tenant->users()->syncWithoutDetaching([$user->id => ['role' => $invitation->role]]);
                $invitation->update(['accepted_at' => now()]);
                Audit::log('member.joined', $user->email, ['role' => $invitation->role]);
            });

            return $tenant;
        });
    }
}
