<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Domain;

enum SystemRoleCode: string
{
    case CompanyOwner = 'company_owner';
    case CompanyAdmin = 'company_admin';
    case DepartmentHead = 'department_head';
    case Employee = 'employee';
    case Accountant = 'accountant';
    case SalesManager = 'sales_manager';
    case ExternalAuditor = 'external_auditor';
    case CnsSubcontractorViewer = 'cns_subcontractor_viewer';
    case AiAgentService = 'ai_agent_service';

    public function scopeCeiling(): DataScope
    {
        return match ($this) {
            self::CompanyOwner => DataScope::HoldingAll,
            self::CompanyAdmin, self::Accountant, self::ExternalAuditor, self::AiAgentService => DataScope::Company,
            self::DepartmentHead => DataScope::DepartmentTree,
            self::Employee => DataScope::Coassignee,
            self::SalesManager => DataScope::Department,
            self::CnsSubcontractorViewer => DataScope::Own,
        };
    }

    public function hierarchyRank(): int
    {
        return match ($this) {
            self::CompanyOwner => 10,
            self::CompanyAdmin => 20,
            self::DepartmentHead => 40,
            self::Employee => 80,
            self::Accountant => 50,
            self::SalesManager => 60,
            self::ExternalAuditor => 90,
            self::CnsSubcontractorViewer => 95,
            self::AiAgentService => 70,
        };
    }
}
