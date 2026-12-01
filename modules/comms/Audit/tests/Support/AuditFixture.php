<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Support;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;

final class AuditFixture
{
    public const ACCOUNT = '0194f3a0-0002-7000-8000-000000000003';
    public const COMPANY = '0194f3a0-0005-7000-8000-000000000006';
    public const FOREIGN_COMPANY = '0194f3a0-0005-7000-8000-000000000007';
    public const ACTOR = '0194f3a0-0004-7000-8000-000000000005';
    public const ROLE = '0194f3a0-0008-7000-8000-000000000009';
    public const ANOTHER_ROLE = '0194f3a0-0008-7000-8000-000000000010';
    public const ENTITY = '0194f3a2-0000-7000-8000-000000000301';

    public static function scope(?TenantBindingExpectation $binding = null, ?string $company = self::COMPANY,
        ?string $role = self::ROLE): ScopeContext
    {
        $binding ??= new TenantBindingExpectation('test-audit-binding', 'audit-test-incarnation', '1');

        return new ScopeContext('flexcrm', self::ACCOUNT, $binding->incarnation, $company,
            $role === null ? ScopeMode::System : ScopeMode::Scoped, $company === null ? [] : [$company],
            $role === null ? null : self::ACTOR, $role,
            SchemaSearchPath::from(['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: $binding);
    }

    public static function input(): array
    {
        return [
            'action' => 'messenger.message.updated',
            'entity_type' => 'message',
            'entity_id' => self::ENTITY,
            'before_diff' => ['name' => 'Raw Name', 'email' => 'private@example.test'],
            'after_diff' => ['body' => ['original' => 'private content'], 'phone' => '+1 555 0100'],
            'ip' => '192.0.2.1',
            'user_agent' => 'private agent',
        ];
    }
}
