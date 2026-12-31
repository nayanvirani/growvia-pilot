<?php

namespace Tests;

use App\Models\Tenant;
use App\Models\User;
use App\Support\SafeHttp;
use App\Tenancy\TenantContext;
use App\Tenancy\Workspaces;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        SafeHttp::$resolver = fn () => ['93.184.216.34'];
    }

    /** @return array{0: User, 1: Tenant} */
    protected function workspace(string $name = 'Acme', string $role = 'owner'): array
    {
        $owner = User::factory()->create();
        $tenant = app(Workspaces::class)->create($owner, $name);
        if ($role === 'owner') {
            return [$owner, $tenant];
        }
        $user = User::factory()->create();
        $tenant->users()->attach($user->id, ['role' => $role]);

        return [$user, $tenant];
    }

    protected function as(User $user, Tenant $tenant): static
    {
        // Each simulated request starts with a clean context, as in production.
        app(TenantContext::class)->set(null);

        app('auth')->shouldUse('web');

        return $this->actingAs($user, 'web')->withHeader('X-Tenant-Id', (string) $tenant->id);
    }

    protected function inTenant(Tenant $tenant, callable $callback): mixed
    {
        return app(TenantContext::class)->run($tenant, $callback);
    }
}
