<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Conversation\ConversationChannel;
use FlexCrm\Modules\Sales\Domain\Conversation\InboundConversation;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgConversationRepository;
use Illuminate\Database\PostgresConnection;
use PDO;

require_once __DIR__.'/CrmTimelinePostgresTestCase.php';

final class ConversationSkipLockedConcurrencyTest extends CrmTimelinePostgresTestCase
{
    public function testTenWorkersClaimFiveUniqueRows(): void
    {
        $ids = $this->seed(5);
        try {
            $results = $this->parallel(10, function (PDO $pdo): string {
                $db = new PostgresConnection($pdo);

                return $db->transaction(function () use ($db, $pdo): string {
                    $this->scope($pdo, $this->companyA);
                    $row = (new PgConversationRepository())->claimNext($db, $this->companyA, $this->actor, null);

                    return $row['id'] ?? '204';
                });
            });
            self::assertSame(5, array_count_values($results)['204'] ?? 0);
            self::assertEqualsCanonicalizing($ids, array_values(array_filter($results, static fn (string $result): bool => $result !== '204')));
        } finally {
            $this->cleanup();
        }
    }

    public function testDirectClaimHasOneWinnerAndOneVersionConflict(): void
    {
        [$id] = $this->seed(1);
        try {
            $results = $this->parallel(2, function (PDO $pdo) use ($id): string {
                $db = new PostgresConnection($pdo);
                try {
                    return $db->transaction(function () use ($db, $pdo, $id): string {
                        $this->scope($pdo, $this->companyA);
                        $row = (new PgConversationRepository())->claim($db, $this->companyA, $this->actor, null, $id, 1);

                        return $row !== null ? '200' : '404';
                    });
                } catch (DomainProblem $error) {
                    return $error->httpStatus().' '.$error->errorCode;
                }
            });
            self::assertEqualsCanonicalizing(['200', '409 occ_version_drift'], $results);
        } finally {
            $this->cleanup();
        }
    }

    public function testRoundRobinWrapsAndSerializesTheCursor(): void
    {
        $this->transaction(function (PostgresConnection $db): void {
            $repo = new PgConversationRepository();
            $department = $this->companyB;
            self::assertSame($this->actor, $repo->rotate($db, $this->companyA, $department, [$this->actor, $this->companyB]));
            self::assertSame($this->companyB, $repo->rotate($db, $this->companyA, $department, [$this->actor, $this->companyB]));
            self::assertSame($this->actor, $repo->rotate($db, $this->companyA, $department, [$this->actor, $this->companyB]));
        });
    }

    public function testClaimNextRespectsDepartmentAndViaLeadTerminalDeal(): void
    {
        $pdo = self::runtime();
        [$db, , , $stages] = $this->sales($pdo);
        $db->beginTransaction();
        try {
            $this->scope($pdo, $this->companyA);
            $repo = new PgConversationRepository();
            $department = $this->companyB;
            $queued = (string) $db->scalar(<<<'SQL'
                INSERT INTO crm.crm_conversations (company_id, channel_type, external_thread_key, queue_department_id)
                VALUES (?, 'chat', 'dept-thread', ?) RETURNING id
                SQL, [$this->companyA, $department], false);
            $claimed = $repo->claimNext($db, $this->companyA, $this->actor, null);
            self::assertSame($queued, $claimed['id'] ?? null);

            [$dealPipe, , $wonStage] = $this->pipeline($pdo, SalesEntity::Deal);
            $deal = $stages->initialize(SalesEntity::Deal, $dealPipe, ['title' => 'Closed deal', 'owner_id' => $this->actor]);
            $stages->move(SalesEntity::Deal, $deal, $wonStage, 1, null, null, null, false);
            [$leadPipe] = $this->pipeline($pdo, SalesEntity::Lead);
            $lead = $stages->initialize(SalesEntity::Lead, $leadPipe, ['title' => 'Converted lead', 'owner_id' => $this->actor]);
            $db->update('UPDATE crm.crm_leads SET converted_deal_id = ? WHERE company_id = ? AND id = ?', [$deal['id'], $this->companyA, $lead['id']]);
            [$reqPipe] = $this->pipeline($pdo, SalesEntity::Request);
            $conv = (string) $db->scalar(<<<'SQL'
                INSERT INTO crm.crm_conversations (company_id, channel_type, external_thread_key, status, closed_at)
                VALUES (?, 'email', 'via-lead-thread', 'closed', clock_timestamp()) RETURNING id
                SQL, [$this->companyA], false);
            $request = $stages->initialize(SalesEntity::Request, $reqPipe, ['subject' => 'Intake', 'intake_channel' => 'api', 'owner_id' => $this->actor]);
            $db->update(
                'UPDATE crm.crm_requests SET conversation_id = ?, converted_lead_id = ? WHERE company_id = ? AND id = ?',
                [$conv, $lead['id'], $this->companyA, $request['id']],
            );

            $latest = $repo->latestForUpdate($db, $this->companyA, new InboundConversation(
                ConversationChannel::Email, 'via-lead-thread', new DateTimeImmutable(),
            ));
            self::assertTrue((bool) ($latest['has_terminal_deal'] ?? false));
        } finally {
            $db->rollBack();
        }
    }

    /** @return list<string> */
    private function seed(int $count): array
    {
        $db = new PostgresConnection(self::runtime());

        return $db->transaction(function () use ($db, $count): array {
            $this->scope($db->getPdo(), $this->companyA);
            $ids = [];
            for ($i = 1; $i <= $count; $i++) {
                $ids[] = $db->scalar(<<<'SQL'
                    INSERT INTO crm.crm_conversations (company_id, channel_type, external_thread_key, priority_rank)
                    VALUES (?, 'email', ?, ?) RETURNING id
                    SQL, [$this->companyA, 'fixture-'.$i, $i], false);
            }

            return $ids;
        });
    }

    private function cleanup(): void
    {
        $db = new PostgresConnection(self::runtime());
        $db->transaction(function () use ($db): void {
            $this->scope($db->getPdo(), $this->companyA);
            $db->delete('DELETE FROM crm.crm_conversations WHERE company_id = ?', [$this->companyA]);
        });
    }
}
