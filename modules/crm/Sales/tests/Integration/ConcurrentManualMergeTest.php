<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgEntityMergeRepository;
use Illuminate\Database\PostgresConnection;
use Throwable;

require_once __DIR__.'/CrmPostgresTestCase.php';

final class ConcurrentManualMergeTest extends CrmPostgresTestCase
{
    public function testSwappedMergeRequestsHaveOneWinnerWithoutDeadlock(): void
    {
        self::assertTrue(function_exists('pcntl_fork'));
        $ids = $this->createPair();
        $workers = [];
        try {
            foreach ([$ids, array_reverse($ids)] as [$survivor, $victim]) {
                $pid = pcntl_fork();
                self::assertGreaterThanOrEqual(0, $pid);
                if ($pid === 0) {
                    exit($this->tryMerge($survivor, $victim));
                }
                $workers[] = $pid;
            }
        } finally {
            $results = [];
            foreach ($workers as $worker) {
                pcntl_waitpid($worker, $status);
                $results[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
            }
            $db = self::admin();
            $db->beginTransaction();
            try {
                $audit = self::sql($db, "SELECT survivor_id, victim_id FROM crm.crm_merge_audit
                    WHERE company_id = ? AND entity_type = 'company'", [$this->companyA])->fetchAll();
                $merged = self::sql($db, 'SELECT id, merged_into_id FROM crm.crm_companies
                    WHERE company_id = ? AND merged_into_id IS NOT NULL', [$this->companyA])->fetchAll();
                self::sql($db, 'DELETE FROM crm.crm_merge_audit WHERE company_id = ?', [$this->companyA]);
                self::sql($db, 'DELETE FROM crm.crm_companies WHERE company_id = ?', [$this->companyA]);
                $db->commit();
            } finally {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
            }
        }

        sort($results);
        self::assertSame([0, 2], $results);
        self::assertCount(1, $audit);
        self::assertCount(1, $merged);
        self::assertSame($audit[0]['survivor_id'], $merged[0]['merged_into_id']);
        self::assertSame($audit[0]['victim_id'], $merged[0]['id']);
    }

    /** @return array{string, string} */
    private function createPair(): array
    {
        $db = self::runtime();
        $db->beginTransaction();
        try {
            $this->scope($db, $this->companyA);
            $ids = self::sql($db, "INSERT INTO crm.crm_companies (company_id, entity_kind, name, normalized_name)
                VALUES (?, 'rf_org', 'First', 'first'), (?, 'rf_org', 'Second', 'second') RETURNING id",
                [$this->companyA, $this->companyA])->fetchAll(\PDO::FETCH_COLUMN);
            $db->commit();

            return $ids;
        } finally {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
        }
    }

    private function tryMerge(string $survivor, string $victim): int
    {
        $pdo = self::runtime();
        $db = new PostgresConnection($pdo);
        $scope = $this->createStub(ScopedDatabasePort::class);
        $scope->method('connection')->willReturn($db);
        $repo = new PgEntityMergeRepository($scope);
        $db->beginTransaction();
        try {
            $pdo->exec("SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '3s'");
            $this->scope($pdo, $this->companyA);
            $rows = $repo->lockPair(RecordType::Company, $this->companyA, $survivor, $victim);
            if ($rows[$survivor]['merged_into_id'] !== null || $rows[$victim]['merged_into_id'] !== null) {
                return 2;
            }
            $repo->merge(RecordType::Company, $this->companyA, $this->actor, $rows[$survivor], $rows[$victim]);
            $db->commit();

            return 0;
        } catch (Throwable) {
            return 3;
        } finally {
            if ($db->transactionLevel() > 0) {
                $db->rollBack();
            }
        }
    }
}
