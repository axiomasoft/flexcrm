<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexChassis\Runtime\TenantSqlGuard;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Vaulter\Contracts\Tenancy\TenantResolver;

final readonly class FlexCrmVaulterTenantResolver implements TenantResolver
{
    public function __construct(private TenantSqlGuard $guard, private DatabaseManager $database) {}

    public function current(): ?string
    {
        try {
            return $this->guard->context($this->database->connection('pgsql'))->scopeId;
        } catch (LogicException) {
            return null;
        }
    }
}
