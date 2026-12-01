<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Seeders;

use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyMode;
use FlexCrm\Modules\AccessControl\Domain\DataScope;
use FlexCrm\Modules\AccessControl\Domain\PermissionKeyValidator;
use FlexCrm\Modules\AccessControl\Domain\SystemRoleCode;
use LogicException;
use stdClass;

final class SystemRoleCatalogDefinition
{
    private const array CRM_ENTITIES = ['company', 'contact', 'request', 'lead', 'deal'];
    private const array CRM_ADMIN = ['view', 'create', 'edit', 'delete', 'move_stage'];
    private const array FINANCE_STAGES = ['contract_signed', 'invoice', 'won'];
    private const array SALES_STAGES = ['new', 'qualification', 'proposal', 'negotiation'];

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
                SystemRoleCode::CnsSubcontractorViewer => self::grants(DataScope::Own, ['cns.object.view', 'cns.work_order.view']),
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
            'access.role' => ['view', 'manage'], 'access.assignment.manage', 'audit.log.view',
            'org.company.edit', 'org.department' => ['view', 'create', 'edit', 'delete'], 'org.settings' => ['view', 'edit'],
            'wsp.member.remove', 'tsk.task' => ['view', 'create', 'edit', 'delete'], 'tsk.project.manage',
            'proc.definition' => ['view', 'edit', 'publish'], 'proc.approval' => ['view', 'decide', 'delegate', 'force_delegate'],
            'sp.entity' => ['create', 'manage'], 'core.view.manage_shared', 'cal.resource' => ['view', 'manage'], 'soc.post.view',
            'mkg.segment' => ['view', 'create', 'edit', 'archive'], 'mkg.campaign' => ['view', 'create', 'edit'],
            'mkg.template' => ['view', 'create', 'edit'], 'mkg.consent.view', 'mkg.sender.view', 'mkg.report.view',
            'att.schedule.manage', 'att.timesheet' => ['view_others', 'export'], 'ai.agent' => ['view', 'manage'],
            'ai.ledger.view', 'office_files.company_drive' => ['read', 'manage'], 'commerce.catalog.manage', 'commerce.price.manage',
        ], self::fields(['amount' => FieldPolicyMode::ReadWrite, 'cost_price' => FieldPolicyMode::ReadWrite,
            'margin' => FieldPolicyMode::ReadWrite, 'inn' => FieldPolicyMode::ReadWrite, 'salary' => $payroll]))
            + self::grants($scope, ['org.company.view', 'org.member' => ['view', 'invite', 'edit']],
                self::fields(['org.member.salary' => $payroll, 'salary' => $payroll]))
            + self::calendarPermissions($scope)
            + self::grants($scope, ['cal.booking.manage', 'cal.sync.manage'], self::fields([]))
            + self::grants($scope, ['tsk.task.submit', 'tsk.task.complete'], condition: ['task_assignee_only' => true])
            + self::grants($scope, ['tsk.task.accept'], condition: ['task_accept_author_or_perm' => $owner])
            + self::grants($scope, ['soc.post.publish_company'], condition: ['requires_ack' => true])
            + self::grants($scope, ['ai.agent.publish'], condition: ['publisher_not_editor' => true]);

        return !$owner ? $common : $common + self::grants($scope, [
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
        $leadOnly = ['dept_membership_filter' => 'lead_only'];
        $fields = self::fields(['amount' => FieldPolicyMode::ReadOnly, 'cost_price' => FieldPolicyMode::Hidden,
            'margin' => FieldPolicyMode::Hidden, 'phone' => FieldPolicyMode::ReadOnly, 'contact.phone' => FieldPolicyMode::ReadOnly]);

        return self::grants(DataScope::DepartmentTree, self::crm(['view', 'edit', 'move_stage']), $fields, $leadOnly)
            + self::grants(DataScope::DepartmentTree, ['org.department.view', 'org.member.view', 'tsk.task' => ['view', 'edit', 'create'],
                'cal.resource.view', 'att.day_session.confirm', 'att.correction.approve', 'att.absence.approve',
                'att.timesheet.view_others', 'ai.agent.view', 'office_files.company_drive.read'], condition: $leadOnly)
            + self::calendarPermissions(DataScope::Own)
            + self::grants(DataScope::DepartmentTree, ['tsk.task.accept'], condition: $leadOnly + ['task_accept_author_or_perm' => true]);
    }

    private static function employeePermissions(): array
    {
        return self::grants(DataScope::Coassignee, ['org.member.view'], self::directoryFields())
            + self::grants(DataScope::Coassignee, ['tsk.task' => ['view', 'edit', 'create'], 'office_files.company_drive.read'],
                condition: ['include_member_of_group' => true])
            + self::grants(DataScope::Own, ['tsk.task.submit', 'tsk.task.complete'], condition: ['task_assignee_only' => true])
            + self::grants(DataScope::Own, ['soc.post.view'], condition: ['requires_ack' => true])
            + self::grants(DataScope::Own, ['cal.event.own', 'ai.agent.view'])
            + self::calendarPermissions(DataScope::Own);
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
            'margin_pct' => FieldPolicyMode::Hidden, 'company.inn' => FieldPolicyMode::ReadOnly, 'contact.phone' => FieldPolicyMode::ReadWrite]);

        return self::grants(DataScope::Department, self::crm(['view']), $fields, $department)
            + self::grants(DataScope::Department, ['org.member.view'], self::directoryFields(), $department)
            + self::grants(DataScope::Own, ['crm.deal' => ['create', 'edit', 'move_stage']], $fields, stages: self::stagePolicy(
                self::SALES_STAGES, ['new' => ['qualification'], 'qualification' => ['proposal'], 'proposal' => ['negotiation']],
            ))
            + self::grants(DataScope::Coassignee, ['tsk.task' => ['view', 'edit', 'create'], 'office_files.company_drive.read'],
                condition: ['include_member_of_group' => true])
            + self::grants(DataScope::Own, ['tsk.task.accept'], condition: ['task_accept_author_only' => true])
            + self::grants(DataScope::Own, ['soc.post.view', 'cal.event.own', 'ai.agent.view',
                'commerce.catalog.view', 'commerce.quote' => ['view', 'create', 'edit'], 'commerce.order' => ['view', 'create', 'edit']])
            + self::calendarPermissions(DataScope::Own);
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

    private static function calendarPermissions(DataScope $scope): array
    {
        return self::grants($scope, [
            'cal.calendar' => ['view', 'edit'], 'cal.event' => ['view', 'view_busy', 'create', 'edit', 'respond'],
            'cal.dav.use',
        ], self::fields([]));
    }

    private static function crm(array $actions): array
    {
        return array_fill_keys(array_map(static fn (string $entity): string => 'crm.'.$entity, self::CRM_ENTITIES), $actions);
    }

    private static function directoryFields(): array
    {
        return self::fields(['id' => FieldPolicyMode::ReadOnly, 'display_name' => FieldPolicyMode::ReadOnly,
            'full_name' => FieldPolicyMode::ReadOnly], FieldPolicyMode::Hidden);
    }

    private static function fields(array $overrides, FieldPolicyMode $default = FieldPolicyMode::ReadWrite): array
    {
        return ['version' => 1, 'default_mode' => $default->value, 'fields' => array_map(
            static fn (FieldPolicyMode|array $rule): array => $rule instanceof FieldPolicyMode ? ['mode' => $rule->value] : $rule, $overrides,
        )];
    }

    private static function stagePolicy(array $visible, array $moves = []): array
    {
        return ['pipelines' => new stdClass(), 'default' => ['visible_stages' => $visible, 'move_transitions' => (object) $moves]];
    }

    private static function grants(DataScope $scope, array $keys, array $fields = [], ?array $condition = null, ?array $stages = null): array
    {
        $grants = [];
        foreach ($keys as $prefix => $actions) {
            foreach (is_int($prefix) ? [$actions] : array_map(static fn (string $a): string => $prefix.'.'.$a, $actions) as $key) {
                $grants[$key] = ['scope' => $scope, 'fields' => $fields, 'condition' => $condition, 'stages' => $stages];
            }
        }

        return $grants;
    }
}
