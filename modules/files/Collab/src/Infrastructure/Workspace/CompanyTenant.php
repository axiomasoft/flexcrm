<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Workspace;

use Vaulter\Contracts\Tenancy\TenantResolver;

final class CompanyTenant implements TenantResolver
{
    public function current(): ?string
    {
        return app()->bound(OfficeAccess::class) ? app(OfficeAccess::class)->current() : null;
    }
}
