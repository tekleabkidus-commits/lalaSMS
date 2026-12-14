<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

final readonly class TenantScope
{
    public function __construct(public string $tenantId)
    {
        if (trim($tenantId) === '') {
            throw new \InvalidArgumentException('Tenant identity required');
        }
    }

    public function assertOwns(string $resourceTenantId): void
    {
        if ($this->tenantId !== $resourceTenantId) {
            throw new \DomainException('Resource not accessible');
        }
    }
}
