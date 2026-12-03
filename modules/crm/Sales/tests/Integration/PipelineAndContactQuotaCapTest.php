<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use PDO;
use PDOException;

require_once __DIR__.'/CrmPostgresTestCase.php';

final class PipelineAndContactQuotaCapTest extends CrmPostgresTestCase
{
    public function testSecondSoloPipelineReturnsQuotaExceeded(): void
    {
        $db = self::runtime();
        $db->beginTransaction();
        try {
            $this->scope($db, $this->companyA);
            $this->consume($db, 'crm.pipeline.create', 'crm.pipelines.active');
            self::sql($db, "INSERT INTO crm.crm_pipelines (company_id, entity_type, code, name)
                VALUES (?, 'deal', 'default', 'Default')", [$this->companyA]);

            $this->expectSqlState($db, 'P0001', function () use ($db): void {
                try {
                    $this->consume($db, 'crm.pipeline.create', 'crm.pipelines.active');
                } catch (PDOException $error) {
                    self::assertStringContainsString('quota_exceeded', $error->getMessage());
                    throw $error;
                }
            });
            self::assertSame(1, (int) self::sql($db, 'SELECT count(*) FROM crm.crm_pipelines WHERE company_id = ?',
                [$this->companyA])->fetchColumn());
        } finally {
            $db->rollBack();
        }
    }

    public function testFiveConcurrentContactCreatesCannotOvershootCap(): void
    {
        self::assertTrue(function_exists('pcntl_fork'));
        $children = [];
        try {
            for ($worker = 0; $worker < 5; $worker++) {
                $pid = pcntl_fork();
                self::assertGreaterThanOrEqual(0, $pid);
                if ($pid === 0) {
                    exit($this->contactAttempt());
                }
                $children[] = $pid;
            }
        } finally {
            $results = [];
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
                $results[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
            }
            $db = self::admin();
            $db->beginTransaction();
            try {
                $this->scope($db, $this->companyA);
                $count = (int) self::sql($db, 'SELECT count(*) FROM crm.crm_contacts WHERE company_id = ?', [$this->companyA])->fetchColumn();
                self::sql($db, 'DELETE FROM crm.crm_contacts WHERE company_id = ?', [$this->companyA]);
                self::sql($db, "DELETE FROM access.acc_quota_counters WHERE company_id = ? AND metric_key = 'crm.contacts.active'", [$this->companyA]);
                $db->commit();
            } finally {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
            }
        }
        sort($results);
        self::assertSame([0, 2, 2, 2, 2], $results);
        self::assertSame(1, $count);
    }

    private function contactAttempt(): int
    {
        $db = self::runtime();
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $db->beginTransaction();
            try {
                $this->scope($db, $this->companyA);
                $this->consume($db, 'crm.contact.create', 'crm.contacts.active');
                self::sql($db, "INSERT INTO crm.crm_contacts (company_id, full_name, normalized_full_name)
                    VALUES (?, 'Contact', 'contact')", [$this->companyA]);
                $db->commit();

                return 0;
            } catch (PDOException $error) {
                $db->rollBack();
                $state = $error->errorInfo[0];
                if ($state === 'P0001' && str_contains($error->getMessage(), 'quota_exceeded')) {
                    return 2;
                }
                if ($state !== '55P03') {
                    return 3;
                }
                // Retry a transient lock denial after the transaction releases its locks.
                usleep(3000);
            }
        }

        return 3;
    }

    private function consume(PDO $db, string $operation, string $metric): void
    {
        self::sql($db, 'SELECT access.consume_entity_quota_v1(?, ?, 1, 1)', [$operation, $metric]);
    }
}
