<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;

require_once __DIR__.'/CrmSalesPostgresTestCase.php';

final class DealsShareRlsAndRelationsCollationTest extends CrmSalesPostgresTestCase
{
    public function testShareAllowsReadOnlyUntilExpiry(): void
    {
        $pdo = self::runtime();
        [$db, , , $stages] = $this->sales($pdo);
        $db->beginTransaction();
        try {
            $this->scope($pdo, $this->companyA);
            [$pipeline] = $this->pipeline($pdo, SalesEntity::Deal);
            $deal = $stages->initialize(SalesEntity::Deal, $pipeline, ['title' => 'Deal', 'owner_id' => $this->actor]);
            $view = fn (): mixed => self::sql($pdo, 'SELECT id FROM crm.crm_deals WHERE id = ?', [$deal['id']])->fetchColumn();
            $this->scope($pdo, $this->companyB);
            self::assertFalse($view());

            $this->scope($pdo, $this->companyA);
            self::sql($pdo, "INSERT INTO crm.crm_entity_shares
                (owner_company_id, shared_with_company_id, entity_type, entity_id, access_level, granted_by)
                VALUES (?, ?, 'deal', ?, 'read', ?)", [$this->companyA, $this->companyB, $deal['id'], $this->actor]);
            $this->scope($pdo, $this->companyB);
            self::assertSame($deal['id'], $view());
            self::assertSame(0, self::sql($pdo, "UPDATE crm.crm_deals SET title = 'Denied' WHERE id = ?", [$deal['id']])->rowCount());
            self::sql($pdo, "SELECT set_config('flexcrm.visible_company_ids', ?, true)", ['{'.$this->companyA.','.$this->companyB.'}']);
            $this->expectSqlState($pdo, '42501', fn () => self::sql($pdo, 'INSERT INTO crm.crm_deals
                (company_id, pipeline_id, stage_id, title, owner_id) VALUES (?, ?, ?, ?, ?)',
                [$this->companyA, $pipeline, $deal['stage_id'], 'Denied', $this->actor]));

            $this->scope($pdo, $this->companyA);
            self::sql($pdo, "UPDATE crm.crm_entity_shares SET expires_at = clock_timestamp() - interval '1 second' WHERE entity_id = ?", [$deal['id']]);
            $this->scope($pdo, $this->companyB);
            self::assertFalse($view());
        } finally {
            $db->rollBack();
        }
    }

    public function testRelationTypesUseByteCollationAndSelfEdgeIsRejected(): void
    {
        $pdo = self::runtime();
        $pdo->beginTransaction();
        try {
            $this->scope($pdo, $this->companyA);
            $id = UuidV7::generate();
            $this->expectSqlState($pdo, '23514', fn () => self::sql($pdo, "INSERT INTO crm.crm_relations
                (company_id, source_type, source_id, relation_type, target_type, target_id, created_by)
                VALUES (?, 'deal', ?, 'related', 'deal', ?, ?)", [$this->companyA, $id, $id, $this->actor]));
            $rows = self::sql($pdo, "SELECT collation_name FROM information_schema.columns
                WHERE table_schema = 'crm' AND table_name = 'crm_relations'
                    AND column_name IN ('source_type', 'relation_type', 'target_type')")->fetchAll(\PDO::FETCH_COLUMN);
            self::assertSame(['C', 'C', 'C'], $rows);
        } finally {
            $pdo->rollBack();
        }
    }
}
