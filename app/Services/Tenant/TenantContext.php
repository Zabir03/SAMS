<?php

declare(strict_types=1);

namespace App\Services\Tenant;

/**
 * THE SINGLE SOURCE OF TRUTH FOR "WHICH SCHOOL AM I IN?"
 *
 * Built once per request by TenantMiddleware, from the AUTHENTICATED USER ROW
 * in the database — never from a request body, query string, header or JWT
 * claim. Registered in the container as an instance, so every repository that
 * asks for one gets the same immutable object.
 *
 * Readonly on purpose. If a service could reassign $tenantId mid-request, the
 * whole isolation argument collapses: any bug that reaches that setter becomes
 * a cross-tenant data breach. Immutability means the only way to act as another
 * tenant is to start a new request and authenticate as one of their users.
 */
final readonly class TenantContext
{
    /**
     * @param array<string> $permissions Effective permission slugs
     */
    public function __construct(
        private ?int $tenantId,
        private int $userId,
        private string $userUid,
        private string $roleSlug,
        private int $roleLevel,
        private array $permissions = [],
        private ?string $tenantUid = null,
        private ?string $tenantName = null,
        private ?int $academicYearId = null,
        private ?int $impersonatorId = null,
    ) {}

    /**
     * The tenant id for scoping queries.
     *
     * Throws for a platform user rather than returning null, because a null
     * silently spreading into a WHERE clause is exactly the bug this whole
     * design exists to prevent. Platform code must use the Platform
     * repositories, which require a SuperAdminContext instead.
     */
    public function id(): int
    {
        if ($this->tenantId === null) {
            throw new \App\Exceptions\TenantViolationException(
                'Attempted to scope a tenant query while acting as a platform user. '
                . 'Platform-wide operations must use a Platform repository.'
            );
        }

        return $this->tenantId;
    }

    public function idOrNull(): ?int      { return $this->tenantId; }
    public function isPlatform(): bool    { return $this->tenantId === null; }
    public function userId(): int         { return $this->userId; }
    public function userUid(): string     { return $this->userUid; }
    public function role(): string        { return $this->roleSlug; }
    public function roleLevel(): int      { return $this->roleLevel; }
    public function tenantUid(): ?string  { return $this->tenantUid; }
    public function tenantName(): ?string { return $this->tenantName; }
    public function academicYearId(): ?int { return $this->academicYearId; }
    public function isImpersonated(): bool { return $this->impersonatorId !== null; }
    public function impersonatorId(): ?int { return $this->impersonatorId; }

    /** @return array<string> */
    public function permissions(): array { return $this->permissions; }

    public function can(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    /** True if the user holds ANY of the given permissions. */
    public function canAny(string ...$permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->can($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Assert that a row belongs to this tenant.
     *
     * The backstop for the rare place that has to work with an already-fetched
     * row. Any failure here means a repository leaked a foreign row, which is a
     * bug worth failing loudly and logging at CRITICAL — not something to
     * handle quietly and continue.
     */
    public function assertOwns(?int $rowTenantId, string $what = 'record'): void
    {
        if ($rowTenantId !== $this->tenantId) {
            throw new \App\Exceptions\TenantViolationException(sprintf(
                'Tenant isolation violation: user %d (tenant %s) touched a %s belonging to tenant %s.',
                $this->userId,
                $this->tenantId === null ? 'platform' : (string) $this->tenantId,
                $what,
                $rowTenantId === null ? 'none' : (string) $rowTenantId
            ));
        }
    }

    /** A copy with the current academic year attached. */
    public function withAcademicYear(int $academicYearId): self
    {
        return new self(
            $this->tenantId, $this->userId, $this->userUid, $this->roleSlug, $this->roleLevel,
            $this->permissions, $this->tenantUid, $this->tenantName,
            $academicYearId, $this->impersonatorId
        );
    }

    /** Safe to log — contains no PII and no credentials. */
    public function toLogContext(): array
    {
        return [
            'tenant_id' => $this->tenantId,
            'user_id'   => $this->userId,
            'role'      => $this->roleSlug,
            'impersonated_by' => $this->impersonatorId,
        ];
    }
}
