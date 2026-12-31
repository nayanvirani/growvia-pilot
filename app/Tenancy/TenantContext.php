<?php

namespace App\Tenancy;

use App\Models\Tenant;
use RuntimeException;

/** Holds the workspace the current request or job acts for. */
class TenantContext
{
    private ?Tenant $tenant = null;

    private ?string $role = null;

    public function set(?Tenant $tenant, ?string $role = null): void
    {
        [$this->tenant, $this->role] = [$tenant, $role];
    }

    public function tenant(): Tenant
    {
        return $this->tenant ?? throw new RuntimeException('No tenant context: refusing to touch tenant-owned data.');
    }

    public function id(): int
    {
        return $this->tenant()->id;
    }

    public function role(): ?string
    {
        return $this->role;
    }

    public function can(string $ability): bool
    {
        $abilities = config('growvia.roles')[$this->role] ?? [];

        return in_array('*', $abilities, true) || in_array($ability, $abilities, true);
    }

    /** Runs a callback as a workspace, then restores whatever was active before. */
    public function run(Tenant $tenant, callable $callback): mixed
    {
        [$previousTenant, $previousRole] = [$this->tenant, $this->role];
        $this->set($tenant);
        try {
            return $callback();
        } finally {
            $this->set($previousTenant, $previousRole);
        }
    }
}
