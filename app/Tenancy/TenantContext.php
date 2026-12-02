<?php

namespace App\Tenancy;

use App\Models\Tenant;
use LogicException;

class TenantContext
{
    private ?Tenant $tenant = null;

    public function set(Tenant $tenant): void
    {
        $this->tenant = $tenant;
    }

    public function current(): Tenant
    {
        return $this->tenant ?? throw new LogicException('Tenant context has not been resolved for this request.');
    }
}
