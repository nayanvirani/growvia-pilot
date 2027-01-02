<?php

namespace App\Tenancy;

use App\Models\Tenant;
use RuntimeException;

/** Holds the workspace the current request or job acts for. */
class TenantContext
{
    private ?Tenant $tenant = null;

    private ?string $role = null;

    /** @var list<string>|null What an owner chose for this person instead of the role. */
    private ?array $own = null;

    public function set(?Tenant $tenant, ?string $role = null, ?array $own = null): void
    {
        [$this->tenant, $this->role, $this->own] = [$tenant, $role, $own];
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
        $abilities = self::abilities($this->role, $this->own);

        return in_array('*', $abilities, true) || in_array($ability, $abilities, true);
    }

    /** Owners can always do everything. */
    public static function abilities(?string $role, ?array $own): array
    {
        return $own === null || $role === 'owner' ? config('growvia.roles')[$role] ?? [] : $own;
    }

    /** Runs a callback as a workspace, then restores whatever was active before. */
    public function run(Tenant $tenant, callable $callback): mixed
    {
        $previous = [$this->tenant, $this->role, $this->own];
        $this->set($tenant);
        try {
            return $callback();
        } finally {
            $this->set(...$previous);
        }
    }
}
