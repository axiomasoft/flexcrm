<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Tests\Integration;

use Closure;
use Flex\Kernel\Database\RlsPolicyBuilder;
use Flex\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\EntityDirectory\Application\Actions\LinkEntitiesAction;
use FlexCrm\Modules\EntityDirectory\Application\Actions\LinkEntitiesInput;
use FlexCrm\Modules\EntityDirectory\Application\Queries\SearchEntitiesInput;
use FlexCrm\Modules\EntityDirectory\Application\Queries\SearchEntitiesQuery;
use FlexCrm\Modules\EntityDirectory\Application\Services\EntityAuthorityService;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityAccessAdapter;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityRelationRepository;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityTypeCatalogRepository;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\SearchReadProjector;
use FlexCrm\Modules\EntityDirectory\Domain\Services\EntityTypeRegistry;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Persistence\PgIdempotencyKeyStore;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Persistence\PgSearchReadProjector;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use Flex\Sdk\Entity\EntityAccessDecision;
use Flex\Sdk\Entity\EntityRef;
use Flex\Sdk\Entity\EntityTypeContributor;
use Flex\Sdk\Entity\EntityTypeDescriptor;
use Flex\Sdk\Entity\EntityTypeKey;
use Flex\Sdk\Entity\RetentionProfile;
use Flex\Sdk\Operations\OperationContext;
use Flex\Sdk\ValueObjects\UuidV7;
use Generator;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EntityDirectoryWireAndSearchIntegrationTest extends TestCase
{
    private const string ACCOUNT = '0194f3a0-0101-7000-8000-000000000001';

    private const string COMPANY = '0194f3a0-0102-7000-8000-000000000002';

    private const string ACTOR = '0194f3a0-0103-7000-8000-000000000003';

    private const string ROLE = '0194f3a0-0104-7000-8000-000000000004';

    private const string DEAL_A = '0194f3a0-0300-7000-8000-00000000000a';

    private const string DEAL_B = '0194f3a0-0300-7000-8000-00000000000b';

    private const string DEAL_HIDDEN = '0194f3a0-0300-7000-8000-00000000000c';

    private const string TASK_T = '0194f3a0-0300-7000-8000-00000000000d';

    /** @var array<string, object> PG 19 emulation of entities.idempotency_keys */
    private array $receipts = [];

    /** @var list<array{sql: string, bindings: array<array-key, mixed>, use_read_pdo: bool, tx_level: int}> */
    private array $statements = [];

    /** @var list<array<string, mixed>> */
    private array $linkedEdges = [];

    public function test_idempotency_key_store_and_search_projector(): void
    {
        // --- Migration: 4 tables x (ENABLE + FORCE + exactly 4 InitPlan policies), 0 cross-schema FK.
        $this->assertEntitiesMigrationDdl();

        // --- Idempotency: a replay with the same JCS hash returns the cached response without re-executing.
        $store = new PgIdempotencyKeyStore($this->connection());
        $action = new LinkEntitiesAction($this->relations(), $this->authority(), $store);
        $ctx = $this->context(idempotencyKey: 'link-deal-a-task-t');
        $input = LinkEntitiesInput::fromMetadata('sales.deal', self::DEAL_A, 'tasks.task', self::TASK_T, 'blocks', ['note' => 'kickoff']);

        $first = $action->execute($input, $ctx);
        self::assertFalse($first->replayed);
        self::assertTrue($first->changed);
        self::assertSame('blocks', $first->relation->relation_kind);
        self::assertCount(1, $this->linkedEdges);

        $replay = $action->execute($input, $ctx);
        self::assertTrue($replay->replayed);
        self::assertSame($first->toArray(), $replay->toArray());
        self::assertCount(1, $this->linkedEdges, 'The replay must not execute the link twice.');

        $claims = array_values(array_filter($this->statements, static fn (array $s): bool => str_contains($s['sql'], 'INSERT INTO entities.idempotency_keys')));
        self::assertCount(2, $claims);
        self::assertStringContainsString('ON CONFLICT (account_scope, idempotency_key) DO SELECT FOR UPDATE', $claims[0]['sql']);
        self::assertStringContainsString('(old.idempotency_key IS NULL) AS is_new', $claims[0]['sql']);
        self::assertSame($claims[0]['bindings'][2], $claims[1]['bindings'][2], 'Identical RFC 8785 JCS hash.');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $claims[0]['bindings'][2]);

        // --- Search: BitmapOr tsv_public / tsv_restricted + trigram 0.35, EntityAuthority post-filter.
        $this->statements = [];
        $projector = new PgSearchReadProjector($this->connection(replica: true));
        $query = new SearchEntitiesQuery($projector, $this->authority(), $this->registry());
        $result = $query->execute(new SearchEntitiesInput('kickof', ['sales.deal'], 10, '0/16B3748'), $this->context());

        self::assertSame([
            ['type' => 'sales.deal', 'id' => self::DEAL_A, 'title' => 'Kickoff deal', 'matched_via' => 'tsv_public', 'redacted_badge' => false],
            ['type' => 'sales.deal', 'id' => self::DEAL_B, 'title' => 'Kick-off retainer', 'matched_via' => 'trgm', 'redacted_badge' => false],
        ], $result->toArray()['hits'], 'The hidden candidate never surfaces.');

        $sql = implode("\n", array_column($this->statements, 'sql'));
        self::assertStringContainsString("WAIT FOR LSN '0/16B3748' WITH (TIMEOUT '2s')", $sql);
        self::assertStringContainsString("set_config('pg_trgm.word_similarity_threshold', ?, true)", $sql);
        self::assertStringContainsString('d.tsv_public @@ p.q', $sql);
        self::assertStringContainsString('d.tsv_restricted @@ p.q', $sql);
        self::assertStringContainsString('p.raw OPERATOR(ext.<%) d.trgm_text', $sql);
        self::assertStringContainsString('d.company_id = ANY (p.company_ids)', $sql);
        $waitStmt = array_values(array_filter($this->statements, static fn (array $s): bool => str_starts_with(ltrim($s['sql']), 'WAIT FOR LSN')));
        self::assertCount(1, $waitStmt);
        self::assertSame(0, $waitStmt[0]['tx_level'], 'WAIT FOR LSN must execute before opening any snapshot.');
        self::assertFalse($waitStmt[0]['use_read_pdo']);
        $recoveryStmt = array_values(array_filter($this->statements, static fn (array $s): bool => str_contains($s['sql'], 'pg_is_in_recovery')));
        self::assertFalse($recoveryStmt[0]['use_read_pdo'], 'pg_is_in_recovery must target the same PDO as WAIT FOR LSN and SEARCH_SQL.');
        $threshold = array_values(array_filter($this->statements, static fn (array $s): bool => str_contains($s['sql'], 'set_config')));
        self::assertSame(['0.35'], $threshold[0]['bindings']);
        self::assertSame(1, $threshold[0]['tx_level']);
        self::assertFalse($threshold[0]['use_read_pdo']);
        self::assertSame(SearchReadProjector::TRIGRAM_WORD_SIMILARITY_THRESHOLD, 0.35);
        $search = array_values(array_filter($this->statements, static fn (array $s): bool => str_contains($s['sql'], 'FROM entities.search_documents')));
        self::assertSame('{'.self::COMPANY.'}', $search[0]['bindings'][4], 'Company scope comes from the signed context.');
        self::assertSame('{sales.deal}', $search[0]['bindings'][5]);
        self::assertSame(1, $search[0]['tx_level']);
        self::assertFalse($search[0]['use_read_pdo']);

        // Calling WAIT FOR LSN on a replica inside an already-open transaction fails closed.
        $replicaConn = $this->connection(replica: true);
        $replicaProjector = new PgSearchReadProjector($replicaConn);
        try {
            $replicaConn->transaction(static fn () => $replicaProjector->search([
                'text' => 'kickoff', 'company_ids' => [self::COMPANY], 'actor_id' => self::ACTOR, 'active_role_id' => self::ROLE,
                'entity_types' => [], 'limit' => 5, 'min_lsn' => '0/16B3748',
            ]));
            self::fail('WAIT FOR LSN inside an active snapshot must be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame('entities.replica_lag', $problem->errorCode);
        }

        // Invalid LSN tokens are rejected before any SQL is built.
        try {
            $projector->search([
                'text' => 'kickoff', 'company_ids' => [self::COMPANY], 'actor_id' => self::ACTOR, 'active_role_id' => self::ROLE,
                'entity_types' => [], 'limit' => 5, 'min_lsn' => "0/1'; DROP TABLE x; --",
            ]);
            self::fail('A malformed LSN must be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame('entities.validation_failed', $problem->errorCode);
        }
    }

    public function test_idempotency_rejects_payload_mismatch(): void
    {
        $store = new PgIdempotencyKeyStore($this->connection());
        $hashA = hash('sha256', 'request-a');
        $hashB = hash('sha256', 'request-b');

        self::assertTrue($store->claim(self::ACCOUNT, 'pay-1', $hashA)['is_new']);
        $store->complete(self::ACCOUNT, 'pay-1', 201, ['ok' => true]);
        $replay = $store->claim(self::ACCOUNT, 'pay-1', $hashA);
        self::assertFalse($replay['is_new']);
        self::assertSame(201, $replay['status_code']);
        self::assertSame(['ok' => true], $replay['response_payload']);

        try {
            $store->claim(self::ACCOUNT, 'pay-1', $hashB);
            self::fail('A different JCS hash under the same key must be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame('entities.idempotency_payload_mismatch', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }

        // Through the action: same key, different target -> 409 and no second edge.
        $action = new LinkEntitiesAction($this->relations(), $this->authority(), $store);
        $ctx = $this->context(idempotencyKey: 'link-mismatch');
        $seeded = $action->execute(new LinkEntitiesInput('sales.deal', self::DEAL_A, 'tasks.task', self::TASK_T), $ctx);
        self::assertTrue($seeded->changed);
        try {
            $rejected = $action->execute(new LinkEntitiesInput('sales.deal', self::DEAL_B, 'tasks.task', self::TASK_T), $ctx);
            self::fail('Reusing the idempotency key with another payload must fail: '.$rejected->relation->relation_id);
        } catch (DomainProblem $problem) {
            self::assertSame('entities.idempotency_payload_mismatch', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }
        self::assertCount(1, $this->linkedEdges);

        // Hidden endpoints are reported exactly like missing ones (anti-oracle).
        try {
            $rejected = $action->execute(new LinkEntitiesInput('sales.deal', self::DEAL_HIDDEN, 'tasks.task', self::TASK_T), $this->context(idempotencyKey: 'link-hidden'));
            self::fail('Linking a hidden entity must fail: '.$rejected->relation->relation_id);
        } catch (DomainProblem $problem) {
            self::assertSame('entities.relation_endpoint_unavailable', $problem->errorCode);
            self::assertSame(404, $problem->httpStatus());
        }
    }

    private function assertEntitiesMigrationDdl(): void
    {
        $recorder = $this->connection();
        $migration = require dirname(__DIR__, 5).'/apps/crm/database/migrations/2026_12_03_000002_create_entities_schema.php';
        $method = new \ReflectionMethod($migration, 'upTenant');
        $method->invoke($migration, $recorder, new RlsPolicyBuilder($recorder, 'entities'));
        $ddl = implode("\n", array_column($this->statements, 'sql'));

        foreach (['entity_type_catalog', 'entity_relations', 'search_documents', 'idempotency_keys'] as $table) {
            self::assertStringContainsString(sprintf('ALTER TABLE "entities"."%s" ENABLE ROW LEVEL SECURITY;', $table), $ddl);
            self::assertStringContainsString(sprintf('ALTER TABLE "entities"."%s" FORCE ROW LEVEL SECURITY;', $table), $ddl);
            foreach (['select' => 'SELECT', 'insert' => 'INSERT', 'update' => 'UPDATE', 'delete' => 'DELETE'] as $suffix => $command) {
                self::assertSame(1, substr_count($ddl, sprintf('CREATE POLICY "%s_%s" ON "entities"."%s" AS PERMISSIVE FOR %s TO "crm_core_runtime", "crm_core_worker"', $table, $suffix, $table, $command)));
            }
        }
        self::assertStringContainsString("(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)", $ddl);
        self::assertStringContainsString('USING gin (tsv_public)', $ddl);
        self::assertStringContainsString('USING gin (tsv_restricted)', $ddl);
        self::assertStringContainsString('USING gin (trgm_text ext.gin_trgm_ops)', $ddl);
        self::assertStringContainsString('PRIMARY KEY (account_scope, idempotency_key)', $ddl);
        self::assertStringNotContainsString('REFERENCES', $ddl, '0 cross-schema FKs.');
        self::assertStringNotContainsString('app.', $ddl);
        $this->statements = [];
    }

    private function registry(): EntityTypeRegistry
    {
        $contributor = new class implements EntityTypeContributor {
            public function entityTypes(): array
            {
                return [
                    new EntityTypeDescriptor(EntityTypeKey::fromString('sales.deal'), 'crm', 'sales.deals', 'Deal', new RetentionProfile(defaultLegalBasis: '152fz_art21'), extensions: ['discussionProfile' => new DiscussionProfile(true), 'driveProfile' => new DriveProfile(true)]),
                    new EntityTypeDescriptor(EntityTypeKey::fromString('tasks.task'), 'crm', 'tasks.tasks', 'Task', new RetentionProfile(defaultLegalBasis: '152fz_art21'), extensions: ['discussionProfile' => new DiscussionProfile(true), 'driveProfile' => new DriveProfile(true)]),
                ];
            }
        };
        $catalog = new class implements EntityTypeCatalogRepository {
            public function listActive(?string $companyId): array
            {
                return [];
            }

            public function find(string $typeKey): ?array
            {
                return null;
            }

            public function findActiveForCompany(array $typeKeys, ?string $companyId): array
            {
                return [];
            }

            public function insert(array $record): array
            {
                return ['record' => $record, 'created' => false];
            }
        };
        $adapter = new class implements EntityAccessAdapter {
            public function supportedTypes(): array
            {
                return ['sales.*', 'tasks.*'];
            }

            public function resolveAccess(array $items, OperationContext $ctx): array
            {
                $out = [];
                foreach ($items as $item) {
                    if ($item->id->value === '0194f3a0-0300-7000-8000-00000000000c') {
                        continue;
                    }
                    $out[(new EntityRef($item->type, $item->id))->toUrn()] = new EntityAccessDecision(
                        $item->type, $item->id, true, ['view', 'link'], 4, 'open', null,
                    );
                }

                return $out;
            }

            public function exists(array $refs, OperationContext $ctx): array
            {
                return [];
            }

            public function summaries(array $refs, OperationContext $ctx): array
            {
                return [];
            }
        };

        return new EntityTypeRegistry([$contributor], $catalog, [$adapter]);
    }

    private function authority(): EntityAuthorityService
    {
        return new EntityAuthorityService($this->registry(), null, static fn (): int => 1_000_000);
    }

    private function relations(): EntityRelationRepository
    {
        $edges = &$this->linkedEdges;

        return new class($edges) implements EntityRelationRepository {
            /** @var list<array<string, mixed>> */
            private array $edges;

            /** @param list<array<string, mixed>> $edges */
            public function __construct(array &$edges)
            {
                $this->edges = &$edges;
            }

            public function link(array $edge, array $eventContext): array
            {
                $this->edges[] = $edge + ['event_context' => $eventContext];

                return ['relation' => [
                    'id' => '0194f3a0-0400-7000-8000-000000000001',
                    'company_id' => $edge['company_id'],
                    'source_type' => $edge['source_type'],
                    'source_id' => $edge['source_id'],
                    'target_type' => $edge['target_type'],
                    'target_id' => $edge['target_id'],
                    'relation_kind' => $edge['relation_kind'],
                    'metadata' => $edge['metadata'],
                    'relation_state' => 'active',
                    'created_by_actor_id' => $edge['created_by_actor_id'],
                    'created_at' => '2026-12-03T09:00:00.000000Z',
                ], 'changed' => true];
            }

            public function unlink(string $companyId, string $relationId, array $eventContext): ?array
            {
                return null;
            }

            public function listFor(string $companyId, EntityRef $anchor, string $direction, int $limit, ?string $afterId = null): array
            {
                return [];
            }
        };
    }

    private function context(?string $idempotencyKey = null): OperationContext
    {
        return new OperationContext(
            appId: 'crm',
            accountId: UuidV7::fromString(self::ACCOUNT),
            activeScopeId: UuidV7::fromString(self::COMPANY),
            scopeMode: 'scoped',
            visibleScopeIds: [self::COMPANY],
            actorId: UuidV7::fromString(self::ACTOR),
            activeRoleId: UuidV7::fromString(self::ROLE),
            scopePath: null,
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('0194f3a0-0105-7000-8000-000000000005'),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadline: 1_000_000 + 5_000 * 1_000_000,
            channel: 'rest',
        );
    }

    /**
     * Recording connection emulating the PG 19 statements of the EntityDirectory adapters.
     */
    private function connection(bool $replica = false): ConnectionInterface
    {
        $receipts = &$this->receipts;
        $log = &$this->statements;
        $handler = static function (string $sql, array $bindings) use (&$receipts, $replica): mixed {
            if (str_contains($sql, 'INSERT INTO entities.idempotency_keys')) {
                [$account, $key, $hash] = $bindings;
                $id = $account.'|'.$key;
                if (! isset($receipts[$id])) {
                    $receipts[$id] = (object) ['request_jcs_hash' => $hash, 'response_payload' => null, 'status_code' => null];

                    return (object) ['request_jcs_hash' => $hash, 'response_payload' => null, 'status_code' => null, 'expired' => false, 'is_new' => true];
                }
                $row = $receipts[$id];

                return (object) ['request_jcs_hash' => $row->request_jcs_hash, 'response_payload' => $row->response_payload, 'status_code' => $row->status_code, 'expired' => false, 'is_new' => false];
            }
            if (str_contains($sql, 'UPDATE entities.idempotency_keys SET response_payload')) {
                [$payload, $status, $account, $key] = $bindings;
                $id = $account.'|'.$key;
                if (! isset($receipts[$id]) || $receipts[$id]->response_payload !== null) {
                    return 0;
                }
                $receipts[$id]->response_payload = $payload;
                $receipts[$id]->status_code = $status;

                return 1;
            }
            if (str_contains($sql, 'pg_is_in_recovery')) {
                return (object) ['replica' => $replica];
            }
            if (str_contains($sql, 'set_config')) {
                return (object) ['threshold' => $bindings[0]];
            }
            if (str_contains($sql, 'FROM entities.search_documents')) {
                return [
                    (object) ['entity_type' => 'sales.deal', 'entity_id' => '0194f3a0-0300-7000-8000-00000000000a', 'company_id' => '0194f3a0-0102-7000-8000-000000000002', 'title' => 'Kickoff deal', 'score' => 0.9, 'matched_via' => 'tsv_public'],
                    (object) ['entity_type' => 'sales.deal', 'entity_id' => '0194f3a0-0300-7000-8000-00000000000c', 'company_id' => '0194f3a0-0102-7000-8000-000000000002', 'title' => 'Hidden kickoff', 'score' => 0.8, 'matched_via' => 'tsv_restricted'],
                    (object) ['entity_type' => 'sales.deal', 'entity_id' => '0194f3a0-0300-7000-8000-00000000000b', 'company_id' => '0194f3a0-0102-7000-8000-000000000002', 'title' => 'Kick-off retainer', 'score' => 0.41, 'matched_via' => 'trgm'],
                ];
            }
            if (str_starts_with(ltrim($sql), 'WAIT FOR LSN')) {
                return true;
            }

            return null;
        };

        return new class($handler, $log) implements ConnectionInterface {
            /** @var list<array{sql: string, bindings: array<array-key, mixed>, use_read_pdo: bool, tx_level: int}> */
            private array $log;

            private int $depth = 0;

            /**
             * @param list<array{sql: string, bindings: array<array-key, mixed>, use_read_pdo: bool, tx_level: int}> $log
             */
            public function __construct(private readonly Closure $handler, array &$log)
            {
                $this->log = &$log;
            }

            public function getDatabaseName(): string
            {
                return 'acc_0123456789abcdef0123456789abcdef';
            }

            public function table($table, $as = null)
            {
                throw new RuntimeException('Query builder unused.');
            }

            public function raw($value)
            {
                return $value;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                return $this->run((string) $query, $bindings, (bool) $useReadPdo);
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $rows = $this->run((string) $query, $bindings, (bool) $useReadPdo);

                return is_array($rows) ? $rows : [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                yield from $this->select($query, $bindings, $useReadPdo);
            }

            public function insert($query, $bindings = []): bool
            {
                $this->run((string) $query, $bindings, false);

                return true;
            }

            public function update($query, $bindings = []): int
            {
                return (int) $this->run((string) $query, $bindings, false);
            }

            public function delete($query, $bindings = []): int
            {
                return (int) $this->run((string) $query, $bindings, false);
            }

            public function statement($query, $bindings = []): bool
            {
                $this->run((string) $query, $bindings, false);

                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                return (int) $this->run((string) $query, $bindings, false);
            }

            public function unprepared($query): bool
            {
                $this->log[] = ['sql' => (string) $query, 'bindings' => [], 'use_read_pdo' => false, 'tx_level' => $this->depth];

                return true;
            }

            public function prepareBindings(array $bindings): array
            {
                return $bindings;
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                ++$this->depth;
                try {
                    return $callback($this);
                } finally {
                    --$this->depth;
                }
            }

            public function beginTransaction(): void
            {
                ++$this->depth;
            }

            public function commit(): void
            {
                $this->depth = max(0, $this->depth - 1);
            }

            public function rollBack($toLevel = null): void
            {
                $this->depth = 0;
            }

            public function transactionLevel(): int
            {
                return $this->depth;
            }

            public function pretend(Closure $callback): array
            {
                return [];
            }

            /**
             * @param array<array-key, mixed> $bindings
             */
            private function run(string $sql, array $bindings, bool $useReadPdo): mixed
            {
                $this->log[] = ['sql' => $sql, 'bindings' => $bindings, 'use_read_pdo' => $useReadPdo, 'tx_level' => $this->depth];

                return ($this->handler)($sql, $bindings);
            }
        };
    }
}
