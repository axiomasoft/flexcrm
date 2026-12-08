<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Concurrency;

use FlexCrm\Verticals\Construction\Domain\Problems\ConstructionProblems;
use FlexCrm\Verticals\Construction\Tests\Security\ConstructionDatabaseTest;
use PDOException;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/../Security/SubcontractorFourContourIsolationTest.php';

#[Group('construction-db')]
final class Ks2AntiOverbillingConcurrency50ConnTest extends ConstructionDatabaseTest
{
    public function testFiftyOverlappingSignaturesSerializeAgainstOneEstimateItem(): void
    {
        self::assertTrue(function_exists('pcntl_fork'), 'The concurrency suite requires pcntl.');
        $db = $this->connection();
        $fixture = $this->fixture($db, 10);
        $acts = [];
        for ($i = 0; $i < 50; $i++) {
            $acts[] = $id = $this->act($db, $fixture);
            $this->transition($db, $id, 'in_review');
        }
        $db = null;

        $workers = [];
        $barrier = tempnam(sys_get_temp_dir(), 'construction-');
        self::assertNotFalse($barrier);
        try {
            foreach ($acts as $id) {
                $pid = pcntl_fork();
                self::assertGreaterThanOrEqual(0, $pid);
                if ($pid === 0) {
                    $connection = $this->connection();
                    $this->scope($connection, $fixture[0]);
                    do {
                        clearstatcache(true, $barrier);
                        if (filesize($barrier) > 0) {
                            break;
                        }
                        usleep(1000);
                    } while (true);
                    try {
                        $connection->beginTransaction();
                        $this->transition($connection, $id, 'pending_sign');
                        $this->lock($connection, $id);
                        $connection->commit();
                        exit(0);
                    } catch (PDOException $error) {
                        $connection->rollBack();
                        exit(ConstructionProblems::databaseProblem((string) $error->errorInfo[0], (string) $error->errorInfo[2])->httpStatus() === 409 ? 1 : 2);
                    }
                }
                $workers[] = $pid;
            }
        } finally {
            file_put_contents($barrier, 'start');
        }
        $outcomes = [0 => 0, 1 => 0];
        foreach ($workers as $pid) {
            pcntl_waitpid($pid, $status);
            self::assertTrue(pcntl_wifexited($status));
            $code = pcntl_wexitstatus($status);
            self::assertArrayHasKey($code, $outcomes, 'Unexpected error or deadlock.');
            $outcomes[$code]++;
        }
        unlink($barrier);
        self::assertSame([10, 40], $outcomes);
        $db = $this->connection();
        $this->scope($db, $fixture[0]);
        self::assertSame('10.0000', $db->query('SELECT sum(l.accepted_qty) FROM cns_ks_act_lines l
            JOIN cns_ks_acts a ON (a.company_id,a.id) = (l.company_id,l.ks_act_id) WHERE a.signed_at IS NOT NULL')->fetchColumn());
    }

    public function testApprovedChangeOrderAndPendingParentGuard(): void
    {
        $db = $this->connection();
        $fixture = [$company, $object, $estimate, $item] = $this->fixture($db);
        $id = $this->act($db, $fixture);
        $destination = $this->act($db, $fixture);
        $co = $this->sql($db, "INSERT INTO cns_change_orders (company_id,object_id,estimate_id,co_number,status)
            VALUES (?,?,?,'CO-1','approved') RETURNING id", [$company, $object, $estimate])->fetchColumn();
        $this->sql($db, 'UPDATE cns_object_estimate_items SET approved_co_delta_qty = 1 WHERE id = ?', [$item]);
        $this->sql($db, 'INSERT INTO cns_ks_act_lines
            (company_id,ks_act_id,estimate_item_id,change_order_id,line_no,accepted_qty,unit_price_minor,line_total_minor)
            VALUES (?,?,?,?,2,1,100,100)', [$company, $id, $item, $co]);
        $this->transition($db, $id, 'in_review');
        $this->transition($db, $id, 'pending_sign');
        $this->rejects('55000', 'CNS_KS_ACT_IMMUTABLE', fn () => $this->sql($db,
            'UPDATE cns_ks_act_lines SET ks_act_id = ? WHERE ks_act_id = ? AND change_order_id IS NOT NULL', [$destination, $id]));
        $this->lock($db, $id);
        $this->rejects('55000', 'CNS_KS_ACT_IMMUTABLE', fn () => $this->transition($db, $id, 'in_review'));
    }
}
