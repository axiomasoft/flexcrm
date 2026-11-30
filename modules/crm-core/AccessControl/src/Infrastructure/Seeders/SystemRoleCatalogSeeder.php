<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Seeders;

use FlexCrm\Modules\AccessControl\Domain\DataScope;
use FlexCrm\Modules\AccessControl\Domain\FieldPolicyMode;
use FlexCrm\Modules\AccessControl\Domain\PermissionKeyValidator;
use FlexCrm\Modules\AccessControl\Domain\SystemRoleCode;
use Illuminate\Database\Connection;
use Illuminate\Database\Seeder;
use LogicException;
use RuntimeException;
use stdClass;

final class SystemRoleCatalogSeeder extends Seeder
{
    private const array CRM_ENTITIES = ['company', 'contact', 'request', 'lead', 'deal'];
    private const array CRM_ADMIN = ['view', 'create', 'edit', 'delete', 'move_stage'];
    private const array FINANCE_STAGES = ['contract_signed', 'invoice', 'won'];
    private const array SALES_STAGES = ['new', 'qualification', 'proposal', 'negotiation'];

    public function __construct(private readonly Connection $database) {}

    public function run(): void
    {
        $db = $this->database;
        if ($db->transactionLevel() !== 0 || $db->getPdo()->inTransaction()) {
            throw new RuntimeException('System role seeding must own its transaction.');
        }
        $catalog = self::catalog();
        $db->transaction(function () use ($db, $catalog): void {
            $this->initializeSeedContext($db);
            foreach (SystemRoleCode::cases() as $role) {
                $id = $this->seedRole($db, $role, $catalog[$role->value]);
                foreach ($catalog[$role->value] as $key => $permission) {
                    $this->seedPermission($db, $id, $key, $permission);
                }
            }
        });
    }

    private function initializeSeedContext(Connection $db): void
    {
        $db->unprepared("SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '60s';");
        if ($db->scalar(<<<'SQL'
            SELECT pg_catalog.current_database() = ?
                AND current_user IN ('crm_core_maintenance', 'crm_core_migrator')
                AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
            SQL, [$db->getDatabaseName()], false) !== true || $db->scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT FROM public.tenant_binding AS b WHERE b.singleton
                  AND b.owner_id = 'tenant-postgres' AND b.protocol IN ('tenant.binding/1', 'tenant-postgres/v1')
                  AND b.resource_ref <> '' AND b.incarnation <> '' AND b.recovery_generation <> ''
                  AND pg_catalog.to_jsonb(b) @> ?::jsonb
            )
            SQL, [json_encode($db->getConfig('tenant_binding') ?? new stdClass(), JSON_THROW_ON_ERROR)], false) !== true) {
            throw new RuntimeException('System role seeding requires the configured tenant database and seed role.');
        }
        $db->selectOne(<<<'SQL'
            SELECT pg_catalog.set_config('flexcrm.company_mode', 'system', true),
                   pg_catalog.set_config('flexcrm.allow_system_seed', 'on', true)
            SQL, [], false);
    }

    private function seedRole(Connection $db, SystemRoleCode $code, array $permissions): string
    {
        $name = ucwords(str_replace('_', ' ', $code->value));
        $db->statement(<<<'SQL'
            INSERT INTO access.acc_roles (code, name, is_system, scope_ceiling, hierarchy_rank)
            VALUES (?, ?, true, ?, ?)
            ON CONFLICT (code) WHERE company_id IS NULL AND deleted_at IS NULL DO NOTHING
            SQL, [$code->value, $name, $code->scopeCeiling()->value, $code->hierarchyRank()]);
        $row = $db->selectOne(<<<'SQL'
            SELECT id, is_system FROM access.acc_roles
            WHERE code = ? AND company_id IS NULL AND deleted_at IS NULL FOR NO KEY UPDATE
            SQL, [$code->value], false);
        if ($row === null || $row->is_system !== true) {
            throw new RuntimeException('A shared custom role occupies the system role code '.$code->value.'.');
        }

        $db->table('access.acc_role_permissions')->where('role_id', $row->id)
            ->whereNotIn('permission_key', array_keys($permissions))->delete();
        $db->update(<<<'SQL'
            UPDATE access.acc_roles SET name = ?, scope_ceiling = ?, hierarchy_rank = ?
            WHERE id = ? AND (name, scope_ceiling, hierarchy_rank) IS DISTINCT FROM (?::varchar, ?::varchar, ?::smallint)
            SQL, [$name, $code->scopeCeiling()->value, $code->hierarchyRank(), $row->id,
            $name, $code->scopeCeiling()->value, $code->hierarchyRank()]);

        return $row->id;
    }

    private function seedPermission(Connection $db, string $role, string $key, array $permission): void
    {
        $segments = explode('.', $key);
        $module = array_shift($segments);
        $action = array_pop($segments) ?? $module;
        $entity = implode('.', $segments) ?: $action;
        $json = static fn (?array $value): ?string => $value === null ? null : json_encode((object) $value, JSON_THROW_ON_ERROR);

        // Skip equal rows before the BEFORE INSERT trigger can bump the role revision.
        $db->statement(<<<'SQL'
            WITH desired AS (
                SELECT ?::uuid AS role_id, ?::varchar AS permission_key, ?::varchar AS module_key,
                       ?::varchar AS entity_key, ?::varchar AS action, ?::varchar AS data_scope,
                       ?::jsonb AS stage_scope_json, ?::jsonb AS field_policy_json, ?::jsonb AS condition_json
            )
            INSERT INTO access.acc_role_permissions
                (role_id, permission_key, module_key, entity_key, action, data_scope, stage_scope_json, field_policy_json, condition_json)
            SELECT d.* FROM desired d
            WHERE NOT EXISTS (
                SELECT FROM access.acc_role_permissions p WHERE p.role_id = d.role_id AND p.permission_key = d.permission_key
                  AND (p.module_key, p.entity_key, p.action, p.data_scope, p.stage_scope_json, p.field_policy_json, p.condition_json, p.effect)
                  IS NOT DISTINCT FROM (d.module_key, d.entity_key, d.action, d.data_scope, d.stage_scope_json, d.field_policy_json, d.condition_json, 'allow'::text)
            )
            ON CONFLICT (role_id, permission_key) DO UPDATE SET
                module_key = EXCLUDED.module_key, entity_key = EXCLUDED.entity_key, action = EXCLUDED.action,
                effect = 'allow', data_scope = EXCLUDED.data_scope, stage_scope_json = EXCLUDED.stage_scope_json,
                field_policy_json = EXCLUDED.field_policy_json, condition_json = EXCLUDED.condition_json
            SQL, [$role, $key, $module, $entity, $action, $permission['scope']->value,
            $json($permission['stages']), $json($permission['fields']), $json($permission['condition'])]);
    }

    /** @return array<string, array<string, array{scope: DataScope, stages: ?array, fields: array, condition: ?array}>> */
    public static function catalog(): array
    {
        $catalog = [];
        foreach (SystemRoleCode::cases() as $role) {
            $permissions = match ($role) {
                SystemRoleCode::CompanyOwner, SystemRoleCode::CompanyAdmin => self::administrativePermissions($role),
                SystemRoleCode::DepartmentHead => self::departmentHeadPermissions(),
                SystemRoleCode::Employee => self::employeePermissions(),
                SystemRoleCode::Accountant => self::accountantPermissions(),
                SystemRoleCode::SalesManager => self::salesPermissions(),
                SystemRoleCode::ExternalAuditor => self::auditorPermissions(),
                SystemRoleCode::CnsSubcontractorViewer => self::grants(DataScope::Own, [
                    'cns.object.view', 'cns.work_order.view',
                ]),
                SystemRoleCode::AiAgentService => self::agentPermissions(),
            };
            foreach ($permissions as $key => $permission) {
                PermissionKeyValidator::assertValid($key);
                if ($permission['scope']->rank() > $role->scopeCeiling()->rank()) {
                    throw new LogicException('Permission exceeds the scope ceiling for '.$role->value.'.');
                }
            }
            $catalog[$role->value] = $permissions;
        }

        return $catalog;
    }

    private static function administrativePermissions(SystemRoleCode $role): array
    {
        $scope = $role->scopeCeiling();
        $owner = $role === SystemRoleCode::CompanyOwner;
        $payroll = $owner ? FieldPolicyMode::ReadWrite : FieldPolicyMode::Hidden;
        $common = self::grants($scope, [
            ...self::crm(self::CRM_ADMIN), 'crm.deal.export', 'crm.deal.import', 'crm.deal.reopen',
            'crm.request.convert_direct', 'crm.request.manage_spam', 'crm.company.archive_with_deals',
            'crm.pipeline.manage', 'crm.timeline.view_finance', 'crm.conversation.edit',
            'org.department' => ['view', 'create', 'edit', 'delete'], 'org.settings' => ['view', 'edit'],
            'wsp.member.remove', 'tsk.task' => ['view', 'create', 'edit', 'delete'], 'tsk.project.manage',
            'proc.definition' => ['view', 'edit', 'publish'], 'proc.approval' => ['view', 'decide', 'delegate', 'force_delegate'],
            'sp.entity' => ['create', 'manage'], 'core.view.manage_shared',
            'cal.resource' => ['view', 'manage'], 'soc.post.view',
            'mkg.segment' => ['view', 'create', 'edit', 'archive'], 'mkg.campaign' => ['view', 'create', 'edit'],
            'mkg.template' => ['view', 'create', 'edit'], 'mkg.consent.view', 'mkg.sender.view', 'mkg.report.view',
            'att.schedule.manage', 'att.timesheet' => ['view_others', 'export'], 'ai.agent' => ['view', 'manage'],
            'ai.ledger.view', 'office_files.company_drive' => ['read', 'manage'], 'commerce.catalog.manage', 'commerce.price.manage',
        ], self::fields(['amount' => FieldPolicyMode::ReadWrite, 'cost_price' => FieldPolicyMode::ReadWrite,
            'margin' => FieldPolicyMode::ReadWrite, 'inn' => FieldPolicyMode::ReadWrite, 'salary' => $payroll]));
        $common += self::grants($scope, ['org.company.view', 'org.member' => ['view', 'invite', 'edit']],
            self::fields(['org.member.salary' => $payroll, 'salary' => $payroll]));
        $common += self::grants($scope, ['tsk.task.submit', 'tsk.task.complete'], condition: ['task_assignee_only' => true]);
        $common += self::grants($scope, ['tsk.task.accept'], condition: ['task_accept_author_or_perm' => $owner]);
        $common += self::grants($scope, ['soc.post.publish_company'], condition: ['requires_ack' => true]);
        $common += self::grants($scope, ['ai.agent.publish'], condition: ['publisher_not_editor' => true]);

        if (!$owner) {
            return $common;
        }

        return $common + self::grants($scope, [
            'org.company' => ['create', 'archive'], 'soc.group' => ['create', 'manage'], 'soc.post' => ['create', 'moderate'],
            'mkg.campaign' => ['launch', 'pause', 'cancel'], 'mkg.consent.manage', 'mkg.sender.manage',
            'att.day_session.confirm', 'att.correction.approve', 'att.absence.approve', 'ai.hitl.approve_delegated',
            'office_files.templates' => ['manage', 'render'], 'commerce.inventory.manage', 'commerce.promotion.manage',
            'commerce.quote' => ['view', 'create', 'edit', 'approve', 'convert'],
            'commerce.order' => ['view', 'create', 'edit', 'approve', 'convert'], 'billing.portal' => ['view', 'upgrade'],
        ]);
    }

    private static function departmentHeadPermissions(): array
    {
        $scope = DataScope::DepartmentTree;
        $leadOnly = ['dept_membership_filter' => 'lead_only'];
        $fields = self::fields(['amount' => FieldPolicyMode::ReadOnly, 'cost_price' => FieldPolicyMode::Hidden,
            'margin' => FieldPolicyMode::Hidden, 'phone' => FieldPolicyMode::ReadOnly, 'contact.phone' => FieldPolicyMode::ReadOnly]);

        return self::grants($scope, self::crm(['view', 'edit', 'move_stage']), $fields, $leadOnly)
            + self::grants($scope, ['org.department.view', 'org.member.view', 'tsk.task' => ['view', 'edit', 'create'],
                'cal.resource.view', 'att.day_session.confirm', 'att.correction.approve', 'att.absence.approve',
                'att.timesheet.view_others', 'ai.agent.view', 'office_files.company_drive.read'], condition: $leadOnly)
            + self::grants($scope, ['tsk.task.accept'], condition: $leadOnly + ['task_accept_author_or_perm' => true]);
    }

    private static function employeePermissions(): array
    {
        return self::grants(DataScope::Coassignee, ['org.member.view'], self::directoryFields())
            + self::grants(DataScope::Coassignee, ['tsk.task' => ['view', 'edit', 'create'], 'office_files.company_drive.read'],
                condition: ['include_member_of_group' => true])
            + self::grants(DataScope::Own, ['tsk.task.submit', 'tsk.task.complete'], condition: ['task_assignee_only' => true])
            + self::grants(DataScope::Own, ['soc.post.view'], condition: ['requires_ack' => true])
            + self::grants(DataScope::Own, ['cal.event.own', 'ai.agent.view']);
    }

    private static function accountantPermissions(): array
    {
        return self::grants(DataScope::Company, ['crm.deal.view'], self::fields([
            'amount' => FieldPolicyMode::ReadWrite, 'inn' => FieldPolicyMode::ReadWrite, 'kpp' => FieldPolicyMode::ReadWrite,
            'bank_account' => FieldPolicyMode::ReadWrite, 'contact.phone' => ['mode' => 'masked', 'mask_strategy' => 'phone_last4'],
            'margin' => FieldPolicyMode::ReadOnly,
        ]), stages: self::stagePolicy(self::FINANCE_STAGES))
            + self::grants(DataScope::Company, ['org.company.view', 'org.member.view', 'att.timesheet.view_others',
                'att.timesheet.export', 'ai.ledger.view', 'billing.portal.view'])
            + self::grants(DataScope::Coassignee, ['tsk.task.view', 'proc.approval.view'])
            + self::grants(DataScope::Own, ['office_files.company_drive.read']);
    }

    private static function salesPermissions(): array
    {
        $department = ['dept_membership_filter' => 'any_membership'];
        $fields = self::fields(['cost_price' => FieldPolicyMode::Hidden, 'margin' => FieldPolicyMode::Hidden,
            'margin_pct' => FieldPolicyMode::Hidden, 'company.inn' => FieldPolicyMode::ReadOnly,
            'contact.phone' => FieldPolicyMode::ReadWrite]);

        return self::grants(DataScope::Department, self::crm(['view']), $fields, $department)
            + self::grants(DataScope::Department, ['org.member.view'], self::directoryFields(), $department)
            + self::grants(DataScope::Own, ['crm.deal' => ['create', 'edit', 'move_stage']], $fields,
                stages: self::stagePolicy(self::SALES_STAGES, [
                    'new' => ['qualification'], 'qualification' => ['proposal'], 'proposal' => ['negotiation'],
                ]))
            + self::grants(DataScope::Coassignee, ['tsk.task' => ['view', 'edit', 'create'], 'office_files.company_drive.read'],
                condition: ['include_member_of_group' => true])
            + self::grants(DataScope::Own, ['tsk.task.accept'], condition: ['task_accept_author_only' => true])
            + self::grants(DataScope::Own, ['soc.post.view', 'cal.event.own', 'ai.agent.view',
                'commerce.catalog.view', 'commerce.quote' => ['view', 'create', 'edit'], 'commerce.order' => ['view', 'create', 'edit']]);
    }

    private static function auditorPermissions(): array
    {
        $phone = ['mode' => FieldPolicyMode::Masked->value, 'mask_strategy' => 'phone_last4'];
        $email = ['mode' => FieldPolicyMode::Masked->value, 'mask_strategy' => 'email_domain'];
        $fields = self::fields(['contact.phone' => $phone, 'phone' => $phone, 'primary_phone' => $phone,
            'contact.email' => $email, 'email' => $email, 'primary_email' => $email, 'salary' => FieldPolicyMode::Hidden,
            'org.member.salary' => FieldPolicyMode::Hidden], FieldPolicyMode::ReadOnly);

        return self::grants(DataScope::Company, [...self::crm(['view']), 'org.company.view', 'org.department.view',
            'att.timesheet.view_others', 'audit.log.view'], $fields)
            + self::grants(DataScope::Own, ['office_files.company_drive.read'], $fields)
            + self::grants(DataScope::None, ['tsk.task.view', 'proc.approval.view'], $fields, ['include_member_of_group' => true]);
    }

    private static function agentPermissions(): array
    {
        $hidden = ['salary' => FieldPolicyMode::Hidden, 'org.member.salary' => FieldPolicyMode::Hidden,
            'passport' => FieldPolicyMode::Hidden, 'bank_account' => FieldPolicyMode::Hidden];

        return self::grants(DataScope::Company, [...self::crm(['view']), 'org.member.view', 'org.department.view'],
            self::fields($hidden, FieldPolicyMode::ReadOnly))
            + self::grants(DataScope::Own, self::crm(['create_draft']), self::fields($hidden))
            + self::grants(DataScope::Coassignee, ['tsk.task.view', 'office_files.company_drive.read'],
                self::fields($hidden, FieldPolicyMode::ReadOnly));
    }

    private static function crm(array $actions): array
    {
        $entities = array_map(static fn (string $entity): string => 'crm.'.$entity, self::CRM_ENTITIES);

        return array_fill_keys($entities, $actions);
    }

    private static function directoryFields(): array
    {
        return self::fields(['id' => FieldPolicyMode::ReadOnly, 'display_name' => FieldPolicyMode::ReadOnly,
            'full_name' => FieldPolicyMode::ReadOnly], FieldPolicyMode::Hidden);
    }

    private static function fields(array $overrides, FieldPolicyMode $default = FieldPolicyMode::ReadWrite): array
    {
        $fields = array_map(static fn (FieldPolicyMode|array $rule): array =>
            $rule instanceof FieldPolicyMode ? ['mode' => $rule->value] : $rule, $overrides);

        return ['version' => 1, 'default_mode' => $default->value, 'fields' => $fields];
    }

    private static function stagePolicy(array $visible, array $moves = []): array
    {
        // Shared roles are seeded before per-company pipelines receive UUIDs.
        return ['pipelines' => new stdClass(), 'default' => ['visible_stages' => $visible, 'move_transitions' => (object) $moves]];
    }

    private static function grants(
        DataScope $scope,
        array $keys,
        array $fields = [],
        ?array $condition = null,
        ?array $stages = null,
    ): array {
        $grants = [];
        foreach ($keys as $prefix => $actions) {
            foreach (is_int($prefix) ? [$actions] : array_map(static fn (string $action): string => $prefix.'.'.$action, $actions) as $key) {
                $grants[$key] = ['scope' => $scope, 'fields' => $fields, 'condition' => $condition, 'stages' => $stages];
            }
        }

        return $grants;
    }
}
