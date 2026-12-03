<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

require_once __DIR__.'/CrmPostgresTestCase.php';

final class SplitRlsAndSharesIsolationTest extends CrmPostgresTestCase
{
    public function testShareGrantsReadOnlyAndExpiresAtClockTime(): void
    {
        $db = self::admin();
        $db->beginTransaction();
        try {
            $db->exec('SET LOCAL ROLE crm_core_maintenance');
            $this->scope($db, null, 'system');
            $systemPipeline = self::sql($db, "INSERT INTO crm.crm_pipelines (entity_type, code, name)
                VALUES ('deal', ?, 'System pipeline') RETURNING id", [$this->companyA])->fetchColumn();
            $sharedCompany = self::sql($db, "INSERT INTO crm.crm_companies
                (company_id, is_holding_master, entity_kind, name, normalized_name)
                VALUES (?, false, 'rf_org', 'Shared Co', 'shared co') RETURNING id", [$this->companyB])->fetchColumn();
            $contact = self::sql($db, "INSERT INTO crm.crm_contacts (company_id, full_name, normalized_full_name)
                VALUES (?, 'Person', 'person') RETURNING id", [$this->companyB])->fetchColumn();
            $mergeAudit = self::sql($db, "INSERT INTO crm.crm_merge_audit
                (company_id, entity_type, survivor_id, victim_id, survivor_before_jsonb, victim_before_jsonb, merged_by)
                VALUES (?, 'company', ?, ?, '{}'::jsonb, '{}'::jsonb, ?) RETURNING id",
                [$this->companyA, $this->companyA, $sharedCompany, $this->actor])->fetchColumn();

            $db->exec('SET LOCAL ROLE crm_core_runtime');
            $this->scope($db, $this->companyA);
            $readContact = 'SELECT id FROM crm.crm_contacts WHERE id = ?';
            $readCompany = 'SELECT id FROM crm.crm_companies WHERE id = ?';
            self::assertFalse(self::sql($db, $readContact, [$contact])->fetchColumn());
            self::assertFalse(self::sql($db, $readCompany, [$sharedCompany])->fetchColumn());
            self::assertSame($systemPipeline, self::sql($db, 'SELECT id FROM crm.crm_pipelines WHERE id = ?', [$systemPipeline])->fetchColumn());
            self::assertSame(0, self::sql($db, 'UPDATE crm.crm_pipelines SET name = ? WHERE id = ?', ['Changed', $systemPipeline])->rowCount());
            $this->expectSqlState($db, '42501', fn () => self::sql($db,
                "INSERT INTO crm.crm_sources (code, name, channel_category) VALUES ('system', 'System', 'manual')"));
            $this->expectSqlState($db, '42501', fn () => self::sql($db,
                'UPDATE crm.crm_merge_audit SET survivor_id = ? WHERE id = ?', [$this->companyB, $mergeAudit]));
            $this->expectSqlState($db, '42501', fn () => self::sql($db,
                'DELETE FROM crm.crm_merge_audit WHERE id = ?', [$mergeAudit]));

            $this->scope($db, $this->companyB);
            $contactShare = self::sql($db, "INSERT INTO crm.crm_entity_shares
                (owner_company_id, shared_with_company_id, entity_type, entity_id, access_level, granted_by, expires_at)
                VALUES (?, ?, 'contact', ?, 'read', ?, clock_timestamp() + interval '1 minute') RETURNING id",
                [$this->companyB, $this->companyA, $contact, $this->actor])->fetchColumn();
            $companyShare = self::sql($db, "INSERT INTO crm.crm_entity_shares
                (owner_company_id, shared_with_company_id, entity_type, entity_id, access_level, granted_by, expires_at)
                VALUES (?, ?, 'company', ?, 'read', ?, clock_timestamp() + interval '1 minute') RETURNING id",
                [$this->companyB, $this->companyA, $sharedCompany, $this->actor])->fetchColumn();
            $this->scope($db, $this->companyA);
            self::assertSame($contact, self::sql($db, $readContact, [$contact])->fetchColumn());
            self::assertSame($sharedCompany, self::sql($db, $readCompany, [$sharedCompany])->fetchColumn());
            self::assertSame(0, self::sql($db, 'UPDATE crm.crm_contacts SET full_name = ? WHERE id = ?', ['Changed', $contact])->rowCount());
            self::assertSame(0, self::sql($db, 'UPDATE crm.crm_companies SET name = ? WHERE id = ?', ['Changed', $sharedCompany])->rowCount());
            self::assertSame(0, self::sql($db, 'DELETE FROM crm.crm_entity_shares WHERE id = ?', [$contactShare])->rowCount());

            $this->scope($db, $this->companyB);
            self::sql($db, 'UPDATE crm.crm_entity_shares SET expires_at = clock_timestamp() WHERE id IN (?, ?)', [$contactShare, $companyShare]);
            $this->scope($db, $this->companyA);
            self::assertFalse(self::sql($db, $readContact, [$contact])->fetchColumn());
            self::assertFalse(self::sql($db, $readCompany, [$sharedCompany])->fetchColumn());
        } finally {
            $db->rollBack();
        }
    }
}
