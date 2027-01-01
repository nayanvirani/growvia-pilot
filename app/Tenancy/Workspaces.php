<?php

namespace App\Tenancy;

use App\Billing\Billing;
use App\Billing\PlanLimits;
use App\Models\AiUsage;
use App\Models\AuditLog;
use App\Models\BrandProfile;
use App\Models\Invitation;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Platform\Devices;
use App\Support\Audit;
use App\Support\UserError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Workspaces
{
    public function __construct(private TenantContext $context, private PlanLimits $limits) {}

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

    /** A client workspace of an agency. It uses the agency's plan, and every owner of the agency owns it too. */
    public function addClient(Tenant $agency, string $name): Tenant
    {
        return $this->context->run($agency, fn () => $this->limits->within('workspaces', function () use ($agency, $name) {
            $tenant = Tenant::create(['name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)), 'plan_id' => $agency->plan_id, 'parent_id' => $agency->id, 'timezone' => $agency->timezone])->refresh();
            $tenant->users()->attach($agency->users()->wherePivot('role', 'owner')->pluck('users.id'), ['role' => 'owner']);
            $subscription = Subscription::firstOrFail();
            Audit::log('client.added', $name);
            $this->context->run($tenant, function () use ($subscription, $name) {
                Subscription::create(Billing::copy($subscription));
                BrandProfile::create();
                Audit::log('workspace.created', $name);
            });

            return $tenant;
        }));
    }

    /** The last owner cannot go, because nobody could manage the workspace any more. */
    public function leave(User $user, Tenant $tenant): void
    {
        DB::transaction(function () use ($user, $tenant) {
            if ($this->onlyOwner($user)->contains('id', $tenant->id)) {
                throw new UserError('You are the only owner. Make somebody else an owner first, or delete the workspace.');
            }
            $this->detach($user, $tenant);
            $this->follow($tenant, $user, null);
        });
    }

    /**
     * People work in client workspaces because they belong to the agency. Without this, somebody who left
     * the agency would still own its clients.
     *
     * @param  ?string  $role  The new role in the agency, or null when the person left it
     */
    public function follow(Tenant $agency, User $user, ?string $role): void
    {
        foreach ($agency->clients()->whereHas('users', fn ($q) => $q->whereKey($user->id))->get() as $client) {
            $owned = $client->users()->whereKey($user->id)->wherePivot('role', 'owner')->exists();
            if ($role === null) {
                $this->detach($user, $client);
            } elseif ($owned && $role !== 'owner') {
                $client->users()->updateExistingPivot($user->id, ['role' => $role]);
            }
            // Somebody has to be able to manage the client.
            if ($owned && $role !== 'owner' && ! $client->users()->wherePivot('role', 'owner')->exists()) {
                $owners = $agency->users()->wherePivot('role', 'owner')->pluck('users.id');
                $client->users()->syncWithoutDetaching($owners->mapWithKeys(fn ($id) => [$id => ['role' => 'owner']])->all());
            }
        }
    }

    /** Deletes a person. What they made stays in the workspaces, without their name. */
    public function deleteUser(User $user): void
    {
        DB::transaction(function () use ($user) {
            if (($alone = $this->onlyOwner($user))->isNotEmpty()) {
                throw new UserError('You are the only owner of '.$alone->pluck('name')->implode(', ').'. Make somebody else an owner first, or delete the workspace.');
            }
            foreach ($user->tenants as $tenant) {
                $this->detach($user, $tenant);
            }
            AuditLog::acrossTenants()->where('actor_id', $user->id)->update(['actor_name' => 'Someone who left']);
            AuditLog::acrossTenants()->where('target', $user->email)->update(['target' => 'Someone who left']);
            Invitation::acrossTenants()->where('email', $user->email)->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            Devices::end($user);
            $user->delete();
        });
    }

    /** Locked, so two owners cannot leave at the same moment. */
    private function onlyOwner(User $user)
    {
        $ids = DB::table('tenant_user')->where('user_id', $user->id)->where('role', 'owner')->pluck('tenant_id');
        $owners = DB::table('tenant_user')->whereIn('tenant_id', $ids)->where('role', 'owner')->lockForUpdate()->get(['tenant_id'])->countBy('tenant_id');

        return Tenant::whereIn('id', $owners->filter(fn ($n) => $n < 2)->keys())->get(['id', 'name']);
    }

    private function detach(User $user, Tenant $tenant): void
    {
        $tenant->users()->detach($user->id);
        $this->context->run($tenant, function () use ($user) {
            Task::where('user_id', $user->id)->update(['user_id' => null]);
            Audit::log('member.left');
        });
    }

    /** Deletes a workspace with everything in it. */
    public function delete(Tenant $tenant): void
    {
        if ($tenant->clients()->exists()) {
            throw new UserError('Delete the client workspaces first. They use the plan of this workspace.');
        }
        DB::transaction(function () use ($tenant) {
            if ($tenant->parent_id) {
                // Credits the client used this month stay counted on the agency's plan.
                AiUsage::acrossTenants()->where('tenant_id', $tenant->id)->update(['tenant_id' => $tenant->parent_id, 'agent_run_id' => null]);
            }
            $tenant->delete();
        });
        Storage::deleteDirectory("media/{$tenant->id}");
        Storage::deleteDirectory("videos/{$tenant->id}");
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
