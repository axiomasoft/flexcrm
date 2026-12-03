<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain;

enum SystemRoleCode: string
{
    case AccountOwner = 'system.account_owner';
    case CompanyAdmin = 'system.company_admin';
    case DepartmentHead = 'system.department_head';
    case StandardEmployee = 'system.employee';
    case ExternalCollaborator = 'system.external_collaborator';

    public function roleCode(): string
    {
        return match ($this) {
            self::AccountOwner => 'system_account_owner',
            self::CompanyAdmin => 'system_company_admin',
            self::DepartmentHead => 'system_department_head',
            self::StandardEmployee => 'system_employee',
            self::ExternalCollaborator => 'system_external_collaborator',
        };
    }

    public function scopeCeiling(): DataScope
    {
        return match ($this) {
            self::AccountOwner => DataScope::HoldingAll,
            self::CompanyAdmin => DataScope::Company,
            self::DepartmentHead => DataScope::DepartmentTree,
            self::StandardEmployee => DataScope::Coassignee,
            self::ExternalCollaborator => DataScope::Own,
        };
    }

    public function hierarchyRank(): int
    {
        return match ($this) {
            self::AccountOwner => 10,
            self::CompanyAdmin => 20,
            self::DepartmentHead => 40,
            self::StandardEmployee => 80,
            self::ExternalCollaborator => 95,
        };
    }
}
