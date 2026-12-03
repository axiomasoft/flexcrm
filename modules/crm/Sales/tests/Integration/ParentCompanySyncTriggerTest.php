<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__.'/CrmPostgresTestCase.php';

final class ParentCompanySyncTriggerTest extends CrmPostgresTestCase
{
    #[DataProvider('relations')]
    public function testInsertAndUpdateRejectMismatchedCompany(?string $parentKind, string $childSql, string $childTable): void
    {
        $db = self::admin();
        $db->beginTransaction();
        try {
            $db->exec('SET LOCAL ROLE crm_core_maintenance');
            $this->scope($db, null, 'system');
            $parentCompany = $parentKind === null ? null : $this->companyA;
            $parent = match ($childTable) {
                'crm_stages' => self::sql($db, "INSERT INTO crm.crm_pipelines (company_id, entity_type, code, name)
                    VALUES (?, 'deal', ?, 'Pipeline') RETURNING id", [$parentCompany, $this->companyA])->fetchColumn(),
                'crm_company_requisites' => self::sql($db, "INSERT INTO crm.crm_companies
                    (company_id, is_holding_master, entity_kind, name, normalized_name)
                    VALUES (?, ?::boolean, 'rf_org', 'Company', 'company') RETURNING id",
                    [$parentCompany, $parentCompany === null ? 'true' : 'false'])->fetchColumn(),
                'crm_company_bank_accounts' => self::sql($db, "INSERT INTO crm.crm_companies
                    (company_id, is_holding_master, entity_kind, name, normalized_name)
                    VALUES (?, ?::boolean, 'rf_org', 'Company', 'company') RETURNING id",
                    [$parentCompany, $parentCompany === null ? 'true' : 'false'])->fetchColumn(),
            };
            if ($childTable === 'crm_company_bank_accounts') {
                $parent = self::sql($db, "INSERT INTO crm.crm_company_requisites
                    (company_id, crm_company_id, preset_type, full_legal_name)
                    VALUES (?, ?, 'rf_org', 'Company') RETURNING id", [$parentCompany, $parent])->fetchColumn();
            }
            $child = self::sql($db, $childSql, [$parentCompany, $parent])->fetchColumn();
            $wrong = $parentCompany === null ? [$this->companyA] : [null, $this->companyB];
            foreach ($wrong as $company) {
                $this->expectSqlState($db, '23514', fn () => self::sql($db, $childSql, [$company, $parent]));
                $this->expectSqlState($db, '23514', fn () => self::sql(
                    $db, "UPDATE crm.{$childTable} SET company_id = ? WHERE id = ?", [$company, $child],
                ));
            }
        } finally {
            $db->rollBack();
        }
    }

    public static function relations(): iterable
    {
        foreach ([null, 'scoped'] as $kind) {
            yield [$kind, "INSERT INTO crm.crm_stages (company_id, pipeline_id, code, name, semantics, win_probability,
                    default_forecast_category) VALUES (?, ?, 'new', 'New', 'open', 15, 'pipeline') RETURNING id", 'crm_stages'];
            yield [$kind, "INSERT INTO crm.crm_company_requisites (company_id, crm_company_id, preset_type, full_legal_name)
                    VALUES (?, ?, 'rf_org', 'Company') RETURNING id", 'crm_company_requisites'];
            yield [$kind, "INSERT INTO crm.crm_company_bank_accounts (company_id, requisite_id, bank_name)
                    VALUES (?, ?, 'Bank') RETURNING id", 'crm_company_bank_accounts'];
        }
    }
}
