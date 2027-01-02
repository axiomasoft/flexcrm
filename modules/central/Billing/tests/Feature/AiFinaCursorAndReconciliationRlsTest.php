<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Feature;

use PDO;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/BilliumSchemaAndPrivilegeAuditTest.php';

#[Group('postgres')]
final class AiFinaCursorAndReconciliationRlsTest extends BilliumDatabaseTestCase
{
    public function test_both_control_tables_enforce_group_a_under_cp_runtime(): void
    {
        $id = 'p86-'.bin2hex(random_bytes(8));
        $owner = $this->owner();
        $owner->insert("INSERT INTO billing.cp_aifina_export_cursors (installation_ref, seller_ref, environment)
            VALUES (?, 'seller', 'test')", [$id]);
        $owner->insert("INSERT INTO billing.cp_aifina_reconciliation_runs
            (installation_ref, seller_ref, environment, period_start, period_end, watermark_seq, ar_open_62_01_minor,
             gl_open_62_01_minor, ar_advances_62_02_minor, gl_advances_62_02_minor, status, break_diagnostics)
            VALUES (?, 'seller', 'test', '2026-01-01', '2026-03-31', 1, 100, 99, 0, 0, 'mismatch', '[]')", [$id]);

        $pdo = $this->connect('cp_runtime');
        $pdo->beginTransaction();
        try {
            $tables = ['cp_aifina_export_cursors', 'cp_aifina_reconciliation_runs'];
            foreach ($tables as $table) {
                $catalog = $pdo->prepare('SELECT relrowsecurity, relforcerowsecurity FROM pg_catalog.pg_class
                    WHERE oid = CAST(? AS regclass)');
                $catalog->execute(['billing.'.$table]);
                self::assertSame([true, false], $catalog->fetch(PDO::FETCH_NUM));
            }
            $set = $pdo->prepare('SELECT pg_catalog.set_config(?, ?, true)');
            foreach ([
                [[$id, 'seller', 'test'], 1],
                [['wrong-installation', 'seller', 'test'], 0],
                [[$id, 'wrong-seller', 'test'], 0],
                [[$id, 'seller', 'live'], 0],
                [['', '', ''], 0],
            ] as [$values, $visible]) {
                foreach (array_combine(['installation_ref', 'seller_ref', 'environment'], $values) as $key => $value) {
                    $set->execute(['billium.'.$key, $value]);
                }
                foreach ($tables as $table) {
                    $query = $pdo->prepare("SELECT count(*) FROM billing.{$table} WHERE installation_ref = ?");
                    $query->execute([$id]);
                    self::assertSame($visible, (int) $query->fetchColumn(), $table);
                }
                if ($visible === 1) {
                    $query = $pdo->prepare('SELECT delta_62_01_minor, delta_62_02_minor
                        FROM billing.cp_aifina_reconciliation_runs WHERE installation_ref = ?');
                    $query->execute([$id]);
                    self::assertSame([1, 0], array_map('intval', $query->fetch(PDO::FETCH_NUM)));
                }
            }
        } finally {
            $pdo->rollBack();
        }
    }
}
