<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyMode;
use FlexCrm\Modules\AccessControl\Domain\PermissionKeyValidator;
use FlexCrm\Modules\AccessControl\Domain\SystemRoleCode;
use FlexCrm\Modules\AccessControl\Infrastructure\Seeders\SystemRoleCatalogSeeder;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/AccessSchemaAndTriggersTest.php';

final class SystemRoleCatalogImmutabilityTest extends AccessPostgresTestCase
{
    #[Group('unit')]
    public function test_catalog_defines_nine_ranked_roles_with_concrete_scoped_permissions(): void
    {
        $catalog = SystemRoleCatalogSeeder::catalog();
        $roles = [];
        foreach (SystemRoleCode::cases() as $role) {
            $roles[$role->value] = [$role->scopeCeiling()->value, $role->hierarchyRank()];
            self::assertNotEmpty($catalog[$role->value]);
            foreach ($catalog[$role->value] as $key => $permission) {
                self::assertTrue(PermissionKeyValidator::isValid($key));
                self::assertLessThanOrEqual($role->scopeCeiling()->rank(), $permission['scope']->rank(), "{$role->value} {$key}");
            }
        }
        self::assertSame([
            'company_owner' => ['holding_all', 10], 'company_admin' => ['company', 20],
            'department_head' => ['department_tree', 40], 'employee' => ['coassignee', 80],
            'accountant' => ['company', 50], 'sales_manager' => ['department', 60],
            'external_auditor' => ['company', 90], 'cns_subcontractor_viewer' => ['own', 95],
            'ai_agent_service' => ['company', 70],
        ], $roles);
        self::assertSame(array_keys($roles), array_keys($catalog));

        $owner = $catalog['company_owner'];
        foreach ([
            'tsk.task.accept', 'soc.group.create', 'soc.group.manage', 'soc.post.moderate', 'soc.post.publish_company', 'soc.post.create',
            'cal.resource.manage', 'mkg.segment.view', 'mkg.segment.create', 'mkg.segment.edit', 'mkg.segment.archive',
            'mkg.campaign.view', 'mkg.campaign.create', 'mkg.campaign.edit', 'mkg.campaign.launch', 'mkg.campaign.pause',
            'mkg.campaign.cancel', 'mkg.template.view', 'mkg.template.create', 'mkg.template.edit', 'mkg.consent.view',
            'mkg.consent.manage', 'mkg.sender.view', 'mkg.sender.manage', 'mkg.report.view', 'sp.entity.create', 'sp.entity.manage',
            'core.view.manage_shared', 'ai.agent.view', 'ai.agent.manage', 'ai.agent.publish', 'ai.ledger.view',
            'ai.hitl.approve_delegated', 'wsp.member.remove', 'att.day_session.confirm', 'att.correction.approve',
            'att.absence.approve', 'att.schedule.manage', 'att.timesheet.view_others', 'att.timesheet.export',
        ] as $key) {
            self::assertArrayHasKey($key, $owner);
        }

        self::assertSame('hidden', $catalog['company_admin']['org.member.view']['fields']['fields']['org.member.salary']['mode']);
        $departmentHead = $catalog['department_head']['crm.deal.view'];
        self::assertSame('lead_only', $departmentHead['condition']['dept_membership_filter']);
        self::assertSame('hidden', $departmentHead['fields']['fields']['cost_price']['mode']);
        self::assertSame('hidden', $departmentHead['fields']['fields']['margin']['mode']);
        self::assertArrayNotHasKey('crm.deal.view', $catalog['employee']);
        $accountant = $catalog['accountant']['crm.deal.view'];
        self::assertSame(['contract_signed', 'invoice', 'won'], $accountant['stages']['default']['visible_stages']);
        self::assertSame('masked', $accountant['fields']['fields']['contact.phone']['mode']);
        self::assertSame('read_only', $accountant['fields']['fields']['margin']['mode']);
        self::assertArrayNotHasKey('crm.deal.edit', $catalog['accountant']);
        $sales = $catalog['sales_manager']['crm.deal.view'];
        self::assertSame('any_membership', $sales['condition']['dept_membership_filter']);
        self::assertSame('hidden', $sales['fields']['fields']['cost_price']['mode']);
        self::assertSame('hidden', $sales['fields']['fields']['margin']['mode']);
        self::assertNotContains('invoice', $catalog['sales_manager']['crm.deal.move_stage']['stages']['default']['visible_stages']);
        foreach (array_keys($catalog['external_auditor']) as $key) {
            self::assertMatchesRegularExpression('/\.(view|view_others|read)\z/', $key);
            self::assertDoesNotMatchRegularExpression('/\A(ai|mcp)\./', $key);
        }
        self::assertSame('masked', $catalog['external_auditor']['crm.contact.view']['fields']['fields']['contact.email']['mode']);
        self::assertSame('hidden', $catalog['external_auditor']['crm.contact.view']['fields']['fields']['salary']['mode']);
        self::assertSame(['cns.object.view', 'cns.work_order.view'], array_keys($catalog['cns_subcontractor_viewer']));
        self::assertArrayHasKey('crm.deal.create_draft', $catalog['ai_agent_service']);
        foreach (['soc.post.publish_company', 'mkg.campaign.launch', 'wsp.member.remove', 'crm.deal.delete'] as $key) {
            self::assertArrayNotHasKey($key, $catalog['ai_agent_service']);
        }
        foreach (['salary', 'passport', 'bank_account'] as $field) {
            self::assertSame('hidden', $catalog['ai_agent_service']['crm.deal.create_draft']['fields']['fields'][$field]['mode']);
        }
        self::assertSame([0, 1, 2, 3], array_map(static fn (FieldPolicyMode $mode): int => $mode->rank(), FieldPolicyMode::cases()));
    }

    #[Group('unit')]
    #[DataProvider('permissionKeys')]
    public function test_permission_validation_matches_the_database_contract(mixed $key, bool $valid): void
    {
        self::assertSame($valid, PermissionKeyValidator::isValid($key));
        if (!$valid) {
            $this->expectException(InvalidArgumentException::class);
        }
        PermissionKeyValidator::assertValid($key);
    }

    public static function permissionKeys(): iterable
    {
        yield 'two segments' => ['module.action', true];
        yield 'five segments' => ['module.a1.b_2.3.action', true];
        yield 'maximum bytes' => [str_repeat('a', 158).'.b', true];
        yield 'too long' => [str_repeat('a', 159).'.b', false];
        yield 'single wildcard' => ['ai.*', false];
        yield 'double wildcard' => ['ai.**', false];
        yield 'nested wildcard' => ['crm.deal.*', false];
        yield 'second segment missing' => ['crm', false];
        yield 'empty segment' => ['crm..view', false];
        yield 'excess depth' => ['a.b.c.d.e.f', false];
        yield 'capital' => ['CRM.deal.view', false];
        yield 'non-ASCII' => ['crm.цена.view', false];
        yield 'newline' => ["crm.deal.view\n", false];
        yield 'number' => [12.0, false];
        yield 'null' => [null, false];
    }

    #[Group('pg-integration')]
    public function test_system_roles_seed_twice_and_trigger_rejects_mutation_even_with_spoofed_flags(): void
    {
        $this->startPostgres();
        $this->seedRoles();
        $admin = $this->admin->getPdo();
        $snapshot = static fn (): array => $admin->query(<<<'SQL'
            SELECT r.code, r.id, r.role_revision, p.id AS permission_id, p.permission_key
            FROM access.acc_roles r JOIN access.acc_role_permissions p ON p.role_id = r.id
            WHERE r.is_system ORDER BY r.code COLLATE "C", p.permission_key COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        $first = $snapshot();
        self::assertCount(9, array_unique(array_column($first, 'code')));
        self::assertGreaterThanOrEqual(28, count(array_unique(array_column($first, 'permission_key'))));
        $this->seedRoles();
        self::assertSame($first, $snapshot());

        $pdo = $this->pdo('crm_core_runtime');
        $this->beginScoped($pdo, mode: 'holding_all');
        try {
            $pdo->exec("SET LOCAL flexcrm.allow_system_seed = 'on'");
            self::expectSqlFailure($pdo, static fn () => $pdo->exec("UPDATE access.acc_roles SET name = 'Mutated' WHERE is_system"),
                '42501', 'system_role_immutable');
            self::expectSqlFailure($pdo, static fn () => $pdo->exec('DELETE FROM access.acc_roles WHERE is_system'),
                '42501', 'system_role_immutable');
            self::expectSqlFailure($pdo, static fn () => $pdo->exec("UPDATE access.acc_role_permissions SET effect = 'deny' WHERE company_id IS NULL"),
                '42501', 'system_role_permissions_immutable');
            self::expectSqlFailure($pdo, static fn () => $pdo->exec('DELETE FROM access.acc_role_permissions WHERE company_id IS NULL'),
                '42501', 'system_role_permissions_immutable');
            self::expectSqlFailure($pdo, static fn () => $pdo->exec(<<<'SQL'
                INSERT INTO access.acc_roles (code, name, scope_ceiling, is_system) VALUES ('forged_role', 'Forged', 'company', true)
                SQL), '42501', 'row-level security');
        } finally {
            $pdo->rollBack();
        }
        self::assertSame($first, $snapshot());
    }

    #[Group('pg-integration')]
    public function test_archive_delete_and_revocation_invalidate_sessions_and_advance_fences(): void
    {
        $this->startPostgres();
        $pdo = $this->pdo('crm_core_runtime');
        $this->beginScoped($pdo);
        try {
            foreach ([
                'role_archived' => 'UPDATE access.acc_roles SET is_archived = true WHERE id = ?',
                'role_deleted' => 'UPDATE access.acc_roles SET deleted_at = now() WHERE id = ?',
                'assignment_revoked' => 'UPDATE access.acc_user_role_assignments SET revoked_at = now() WHERE id = ?',
            ] as $reason => $mutation) {
                $role = $this->insertRole($pdo, self::COMPANY);
                $principal = UuidV7::generate();
                $assignment = $this->insertAssignment($pdo, self::COMPANY, $principal, $role);
                $session = $this->insertSession($pdo, self::COMPANY, $principal, $role, $assignment);

                $fence = static fn (): int => (int) self::execute($pdo,
                    "SELECT access_epoch FROM access.acc_epoch_fence WHERE principal_type = 'user' AND principal_id = ? AND company_id = ?",
                    [$principal, self::COMPANY])->fetchColumn();
                self::assertSame(1, $fence());
                self::execute($pdo, $mutation, [$reason === 'assignment_revoked' ? $assignment : $role]);
                $result = self::execute($pdo, <<<'SQL'
                    SELECT invalidated_at IS NOT NULL AS invalidated, invalidation_reason, session_epoch
                    FROM access.acc_active_role_sessions WHERE id = ?
                    SQL, [$session])->fetch(PDO::FETCH_ASSOC);
                self::assertSame(['invalidated' => true, 'invalidation_reason' => $reason, 'session_epoch' => 2], $result);
                self::assertSame(2, $fence());
            }
        } finally {
            $pdo->rollBack();
        }
    }
}
