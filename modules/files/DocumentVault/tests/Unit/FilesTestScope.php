<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;

final class FilesTestScope
{
    public const COMPANY = '0194f3a0-0005-7000-8000-000000000001';
    public const OTHER_COMPANY = '0194f3a0-0005-7000-8000-000000000002';
    public const ACTOR = '0194f3a0-0005-7000-8000-000000000003';
    public const ROLE = '0194f3a0-0005-7000-8000-000000000004';

    public static function vault(string $company = self::COMPANY, string $role = self::ROLE): VaultScope
    {
        return new FilesScope(self::forCompany($company, $role));
    }

    public static function forCompany(string $company = self::COMPANY, string $role = self::ROLE): ScopeContext
    {
        return new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::COMPANY,
            incarnation: 'test-incarnation',
            scopeId: $company,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$company],
            actorId: self::ACTOR,
            activeRoleId: $role,
            searchPath: SchemaSearchPath::from(['files', 'ext']),
            extensionGucs: ['vaulter.tenant_id' => self::OTHER_COMPANY],
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation('pg/test', 'test-incarnation', '1'),
        );
    }
}
