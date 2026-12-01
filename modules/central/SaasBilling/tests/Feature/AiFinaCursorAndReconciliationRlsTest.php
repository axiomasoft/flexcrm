<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Feature;

use Billium\Platform\Data\Accounting\AccountingSourceRecord;
use Billium\Platform\Internal\Accounting\AccountingFactMapper;
use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\SaasBilling\Application\AckAiFinaCursorHandler;
use FlexCrm\Modules\SaasBilling\Application\ExportAiFinaFactsHandler;
use FlexCrm\Modules\SaasBilling\Domain\Accounting\SourceFactRefGenerator;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;
use FlexCrm\Modules\SaasBilling\Infrastructure\Accounting\AiFinaEventPublisher;
use FlexCrm\Modules\SaasBilling\Infrastructure\Accounting\AiFinaExportCursorRepository;
use FlexCrm\Modules\SaasBilling\Infrastructure\Accounting\BilliumAccountingMapperAdapter;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/BilliumSchemaAndPrivilegeAuditTest.php';

#[Group('postgres')]
final class AiFinaCursorAndReconciliationRlsTest extends BilliumDatabaseTestCase
{
    public function test_fact_replay_reuses_the_row_and_both_transports_use_the_same_fact(): void
    {
        $scope = new BillingScope('p86-'.bin2hex(random_bytes(8)), 'seller', 'test');
        $record = new AccountingSourceRecord(
            'accounting.source.v1', 'invoice.issued', $scope->installationRef, $scope->sellerRef, $scope->environment,
            'ledger:core', 'invoice-1', 1, new DateTimeImmutable('2026-11-19T12:00:00Z'),
            ['invoice_ref' => 'invoice-1', 'total_minor' => 100, 'currency' => 'RUB'],
        );
        $mapper = new BilliumAccountingMapperAdapter(new AccountingFactMapper(), new SourceFactRefGenerator(new JcsCanonicalizer()));
        $worker = $this->repository('cp_worker');
        $seq = $worker->ingest($mapper, $record, 'invoice-1', 1);
        self::assertNotNull($seq);
        self::assertSame($seq, $worker->ingest($mapper, $record, 'invoice-1', 1));

        $runtime = $this->repository('cp_runtime');
        $pull = new ExportAiFinaFactsHandler($runtime);
        $page = $pull->execute($scope, 0);
        self::assertCount(1, $page['facts']);
        self::assertSame((string) $seq, $page['next_seq']);
        self::assertSame($page, $pull->execute($scope, 0));

        $publisher = new AiFinaEventPublisher($worker);
        $deliver = static function (string $channel, string $event, array $row) use ($page): bool {
            self::assertSame('billing/test/seller/accounting-facts', $channel);
            self::assertSame('billing.aifina.fact_emitted', $event);
            self::assertSame($page['facts'][0], $row);

            return true;
        };
        self::assertSame(1, $publisher->publishPending($scope, $deliver));
        self::assertSame(0, $publisher->publishPending($scope, $deliver));
        self::assertSame($page, $pull->execute($scope, null));
        $ack = new AckAiFinaCursorHandler($runtime);
        self::assertSame((string) $seq, $ack->execute($scope, $seq));
        self::assertSame((string) $seq, $ack->execute($scope, 0));
        self::assertSame(['facts' => [], 'next_seq' => (string) $seq], $pull->execute($scope, null));
    }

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

    private function repository(string $role): AiFinaExportCursorRepository
    {
        $pdo = $this->connect($role);
        $connection = new PostgresConnection($pdo, (string) $pdo->query('SELECT current_database()')->fetchColumn());
        $manager = $this->createMock(DatabaseManager::class);
        $manager->expects($this->atLeastOnce())->method('connection')->with('billing')->willReturn($connection);

        return new AiFinaExportCursorRepository($manager);
    }
}
