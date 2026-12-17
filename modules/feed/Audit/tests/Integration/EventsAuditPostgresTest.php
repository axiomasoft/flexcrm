<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Integration;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Audit\Application\Actions\AppendAuditRecordAction;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Modules\Audit\Domain\AuditCursor;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditLog;
use FlexCrm\Modules\Audit\Infrastructure\Security\JcsAuditCanonicalizer;
use FlexCrm\Modules\Audit\Infrastructure\Transport\AuditIngestor;
use FlexCrm\Modules\Audit\Tests\Support\AuditFixture as Fixture;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;

require_once dirname(__DIR__).'/Support/AuditFixture.php';

#[Group('postgres')]
final class EventsAuditPostgresTest extends ServiceComponentTestCase
{
    public function testWormRejectsParentAndChildMutationsUnderRuntimeAndOwner(): void
    {
        $runtime = $this->runtimeConnection();
        $owner = $this->connection('feed_owner', 'TEST_AUDIT_OWNER_PASSWORD');
        self::assertGreaterThanOrEqual(190000, (int) $runtime->scalar('SHOW server_version_num'));
        self::assertSame('feed_owner', $owner->scalar('SELECT current_user'));
        $child = $runtime->scalar("SELECT 'sys_audit_log_' || to_char(clock_timestamp() AT TIME ZONE 'UTC', 'YYYY_MM')");
        self::assertMatchesRegularExpression('/^sys_audit_log_[0-9]{4}_[0-9]{2}$/D', $child);

        foreach ([$runtime, $owner] as $db) {
            foreach (['sys_audit_log', $child] as $table) {
                foreach (["UPDATE audit.{$table} SET action = 'audit.changed'",
                    "DELETE FROM audit.{$table}", "TRUNCATE TABLE audit.{$table}"] as $sql) {
                    try {
                        $db->transaction(static fn () => $db->statement($sql));
                        self::fail('WORM mutation succeeded.');
                    } catch (QueryException $error) {
                        self::assertSame('42501', $error->errorInfo[0]);
                    }
                }
            }
        }
        self::assertSame(0, (int) $owner->scalar(<<<'SQL'
            SELECT count(*) FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid
            WHERE i.inhparent = 'audit.sys_audit_log'::regclass
              AND pg_get_expr(c.relpartbound, c.oid) = 'DEFAULT'
            SQL));
    }

    public function testSlowTransactionKeepsBothRecordsBehindSnapshotXmin(): void
    {
        $slow = $this->runtimeConnection();
        $fast = $this->app->make(DatabaseManager::class)->connectUsing('audit-fast', $slow->getConfig());
        $reader = $this->app->make(DatabaseManager::class)->connectUsing('audit-reader', $slow->getConfig());
        $scope = Fixture::scope($this->binding($slow));
        $cursor = new AuditCursor((string) $reader->scalar('SELECT pg_snapshot_xmin(pg_current_snapshot())::text'));
        [$a, $b] = TenantSqlTransaction::run($slow, $scope, function () use ($slow, $fast, $reader, $scope, $cursor): array {
            $a = $this->append($slow)->handle($scope, Fixture::input(), (string) Uuid::uuid7(), ['type' => 'human'], null);
            $b = $this->append($fast)->handle($scope, Fixture::input(), (string) Uuid::uuid7(), ['type' => 'human'], null);
            usleep(1_000_000);
            self::assertNotContains($b, array_column($this->log($reader)->poll($scope, $cursor, 10000), 'id'));

            return [$a, $b];
        });
        $all = array_column($this->log($reader)->poll($scope, $cursor, 10000), 'id');
        self::assertSame([$a, $b], array_values(array_intersect($all, [$a, $b])));
    }

    public function testReplayKeepsOneScrubbedRowAndDirectRuntimeRlsHidesForeignCompany(): void
    {
        $db = $this->runtimeConnection();
        $binding = $this->binding($db);
        $scope = Fixture::scope($binding);
        $foreign = Fixture::scope($binding, Fixture::FOREIGN_COMPANY);
        $key = (string) Uuid::uuid7();
        $append = $this->append($db);
        $actor = ['type' => 'human', 'id' => Fixture::ACTOR, 'active_role_id' => Fixture::ROLE];
        $id = $append->handle($scope, Fixture::input(), $key, $actor, null);
        self::assertSame($id, $append->handle($scope, Fixture::input(), $key, $actor, null));
        $hidden = $append->handle($foreign, Fixture::input(), (string) Uuid::uuid7(), $actor, null);
        $row = $this->log($db)->event($scope, $id);
        self::assertSame(AuditRedactor::CHANGE, $row['before_diff']);
        self::assertSame(AuditRedactor::CHANGE, $row['after_diff']);
        self::assertNull($this->log($db)->event($scope, $hidden));

        TenantSqlTransaction::readOnly($db, $scope, static function () use ($db, $key, $hidden): void {
            $statement = $db->getPdo()->prepare('SELECT count(*) FROM audit.sys_audit_log WHERE id = ?');
            $statement->execute([$hidden]);
            self::assertSame(0, (int) $statement->fetchColumn());
            self::assertSame(1, (int) $db->scalar('SELECT count(*) FROM audit.sys_audit_log WHERE operation_id = ?', [$key]));
        });
    }

    public function testOutOfOrderAuditDeliveryKeepsAttemptsAtZero(): void
    {
        $db = $this->runtimeConnection();
        $worker = $this->connection('feed_worker', 'TEST_AUDIT_WORKER_PASSWORD');
        $owner = $this->connection('feed_owner', 'TEST_AUDIT_OWNER_PASSWORD');
        $scope = Fixture::scope($this->binding($db));
        $writer = new OutboxWriter();
        $eventId = (string) Uuid::uuid7();
        $event = $writer->buildEnvelope(
            eventId: $eventId, eventType: 'messenger.message.updated', producerCell: 'comms', routingScope: 'intra_account',
            accountId: Fixture::ACCOUNT, scopeId: Fixture::COMPANY, originScopeType: 'entity', originScopeId: Fixture::ENTITY,
            actorType: 'system', actorId: null, activeRoleId: null, orderingKey: 'audit-test:'.$eventId, orderingSeq: 2,
            revision: 2, traceparent: null, payload: ['after_diff' => ['body' => 'private']],
        );
        TenantSqlTransaction::run($db, $scope, fn () => $writer->write($db, $event, [AuditIngestor::CONSUMER]));
        $handler = new AuditIngestor($this->append($worker), fn (?string $company) => Fixture::scope($scope->binding, $company, null));
        $result = (new FencedConsumer())->consumeBatch($worker, $handler, 'audit-order-test', 100);
        self::assertGreaterThanOrEqual(1, $result->deferredCount);
        $delivery = $owner->selectOne('SELECT attempts, out_of_order_deferrals FROM integration.deliveries WHERE event_id = ?', [$eventId]);
        self::assertNotNull($delivery);
        self::assertSame(0, (int) $delivery->attempts);
        self::assertSame(1, (int) $delivery->out_of_order_deferrals);
        $count = TenantSqlTransaction::readOnly($db, $scope, static fn () =>
            $db->scalar('SELECT count(*) FROM audit.sys_audit_log WHERE operation_id = ?', [$eventId]));
        self::assertSame(0, (int) $count);
    }

    public function testFencedDeliveryAppendsAnOpaqueOriginId(): void
    {
        $db = $this->runtimeConnection();
        $worker = $this->connection('feed_worker', 'TEST_AUDIT_WORKER_PASSWORD');
        $scope = Fixture::scope($this->binding($db));
        $writer = new OutboxWriter();
        $eventId = (string) Uuid::uuid7();
        $origin = 'external:thread-42';
        $event = $writer->buildEnvelope(
            eventId: $eventId, eventType: 'messenger.message.updated', producerCell: 'comms', routingScope: 'intra_account',
            accountId: Fixture::ACCOUNT, scopeId: Fixture::COMPANY, originScopeType: 'entity', originScopeId: $origin,
            actorType: 'system', actorId: null, activeRoleId: null, orderingKey: 'audit-test:'.$eventId, orderingSeq: 1,
            revision: 1, traceparent: null, payload: ['after_diff' => ['body' => 'private']],
        );
        TenantSqlTransaction::run($db, $scope, fn () => $writer->write($db, $event, [AuditIngestor::CONSUMER]));
        $handler = new AuditIngestor($this->append($worker), fn (?string $company) => Fixture::scope($scope->binding, $company, null));
        $result = (new FencedConsumer())->consumeBatch($worker, $handler, 'audit-origin-test', 100);

        self::assertGreaterThanOrEqual(1, $result->ackedCount);
        $rows = $this->log($db)->page($scope, null, null, 100);
        $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['operation_id'] === $eventId));
        self::assertCount(1, $rows);
        self::assertSame(Uuid::uuid5(Fixture::ACCOUNT, "flexcrm.audit.origin.v1\0comms\0entity\0".$origin)->toString(), $rows[0]['entity_id']);
        self::assertSame(AuditRedactor::CHANGE, $rows[0]['after_diff']);
    }

    public function testAssignmentDeliveriesKeepOneRedactedRecordPerOperationOnReplay(): void
    {
        $db = $this->runtimeConnection();
        $producer = $this->connection('crm_core_runtime', 'FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME');
        $worker = $this->connection('feed_worker', 'TEST_AUDIT_WORKER_PASSWORD');
        $scope = Fixture::scope($this->binding($db));
        $handler = new AuditIngestor($this->append($worker), fn (?string $company) => Fixture::scope($scope->binding, $company, null));
        $writer = new OutboxWriter();
        $user = (string) Uuid::uuid7();
        foreach (['access.assignment.granted', 'access.assignment.revoked', 'access.assignment.granted', 'access.assignment.granted'] as $index => $type) {
            $company = $index === 3 ? Fixture::FOREIGN_COMPANY : Fixture::COMPANY;
            $target = Fixture::scope($scope->binding, $company);
            if ($index !== 1) {
                $assignment = (string) Uuid::uuid7();
            }
            $id = (string) Uuid::uuid7();
            $event = $writer->buildEnvelope(
                eventId: $id, eventType: $type, producerCell: 'crm', routingScope: 'intra_account',
                accountId: Fixture::ACCOUNT, scopeId: $company, originScopeType: 'company', originScopeId: $company,
                actorType: 'human', actorId: Fixture::ACTOR, activeRoleId: Fixture::ROLE, orderingKey: 'access:user:'.$user,
                orderingSeq: 1, revision: $index + 2, traceparent: '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01', payload: [
                    'company_id' => $company, 'assignment_id' => $assignment, 'user_id' => $user,
                    'role_id' => Fixture::ANOTHER_ROLE, 'access_epoch' => $index + 2,
                ],
            );
            $publish = fn () => $writer->write($producer, $event, ['comms', 'files', 'ai', AuditIngestor::CONSUMER],
                assignOrderingSequence: true);
            if ($index === 0) {
                try {
                    TenantSqlTransaction::run($producer, $target, static function () use ($publish): void {
                        $publish();
                        throw new \RuntimeException('rollback');
                    });
                } catch (\RuntimeException $error) {
                    self::assertSame('rollback', $error->getMessage());
                }
            }
            TenantSqlTransaction::run($producer, $target, $publish);
            $batch = (new FencedConsumer())->consumeBatch($worker, $handler, 'audit-assignment-test', 100);
            self::assertGreaterThanOrEqual(1, $batch->ackedCount);
            self::assertSame(0, $batch->deferredCount);
            $handler->handle(new ConsumedDelivery((string) Uuid::uuid7(), '', $id, '', (string) Uuid::uuid7(), null, 2, 0, $event));
            $rows = array_values(array_filter($this->log($db)->page($target, null, null, 100),
                static fn (array $row): bool => $row['operation_id'] === $id));
            self::assertCount(1, $rows);
            if ($index === 3) {
                self::assertNull($this->log($db)->event($scope, $rows[0]['id']));
            }
            self::assertSame($assignment, $rows[0]['entity_id']);
            self::assertSame($type, $rows[0]['action']);
            self::assertSame($index !== 1 ? null : AuditRedactor::CHANGE, $rows[0]['before_diff']);
            self::assertSame($index !== 1 ? AuditRedactor::CHANGE : null, $rows[0]['after_diff']);
            self::assertStringNotContainsString($user, json_encode($rows, JSON_THROW_ON_ERROR));
        }
    }

    private function binding(Connection $db): TenantBindingExpectation
    {
        $row = $db->selectOne('SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        self::assertNotNull($row);

        return new TenantBindingExpectation($row->resource_ref, $row->incarnation, $row->recovery_generation, $row->protocol, $row->owner_id);
    }

    private function connection(string $role, string $passwordVariable): Connection
    {
        $password = getenv($passwordVariable);
        self::assertIsString($password, "{$passwordVariable} must identify the isolated qualification role.");
        $config = $this->runtimeConnection()->getConfig();
        unset($config['url'], $config['name']);

        return $this->app->make(DatabaseManager::class)->connectUsing('audit-'.$role,
            array_replace($config, ['username' => $role, 'password' => $password]), true);
    }

    private function append(Connection $db): AppendAuditRecordAction
    {
        return new AppendAuditRecordAction(new AuditRedactor(), $this->log($db));
    }

    private function log(Connection $db): PgAuditLog
    {
        return new PgAuditLog($db, new AuditCanonicalRow(new JcsAuditCanonicalizer(new JcsCanonicalizer())));
    }
}
