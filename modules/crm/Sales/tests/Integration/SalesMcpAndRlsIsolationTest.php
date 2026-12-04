<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\OperationChannel;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\OperationRequestEnvelope;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use FlexChassis\Runtime\Operations\PipelineHooks;
use FlexCrm\Modules\Sales\Application\Queries\GetSalesEntityCardInput;
use FlexCrm\Modules\Sales\Application\Queries\GetSalesEntityCardQuery;
use FlexCrm\Modules\Sales\Domain\Contracts\CompanyRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\ContactRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\DealRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRequestRepository;
use FlexCrm\Modules\Sales\Presentation\Manifest\SalesModuleManifest;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Illuminate\Database\ConnectionInterface;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

require_once dirname(__DIR__).'/Unit/bootstrap.php';

final class SalesMcpAndRlsIsolationTest extends TestCase
{
    public function testManifestExports22CanonicalMcpToolsAndOneWireOnlyOperation(): void
    {
        $root = dirname(__DIR__, 5);
        if (! class_exists(SdkManifestBridge::class)) {
            require_once $root.'/tools/src/Manifest/SdkManifestBridge.php';
        }

        $manifest = new SalesModuleManifest();
        $bridge = new SdkManifestBridge();
        $spec = $bridge->bridgeModuleManifest($manifest);

        self::assertCount(23, $spec->operations);
        self::assertCount(2, $spec->eventConsumers);

        $mcpNames = [];
        $wireOnlyOps = [];

        foreach ($spec->operations as $op) {
            if ($op->mcp === null) {
                $wireOnlyOps[] = $op->operationId;
                self::assertNull($op->rest);
                self::assertNotNull($op->wire);

                continue;
            }
            $name = (string) $op->mcp['name'];
            self::assertMatchesRegularExpression('/^(?!mcp__)[a-z][a-z0-9_]{2,63}$/', $name);
            self::assertStringNotContainsString('.', $name);
            $mcpNames[] = $name;
        }

        self::assertCount(22, $mcpNames);
        self::assertSame(['sales.conversations.ingest_wire'], $wireOnlyOps);
        self::assertContains('sales_get_entity_card', $mcpNames);
        self::assertContains('sales_move_deal_stage', $mcpNames);
        self::assertContains('sales_merge_entities', $mcpNames);
    }

    public function testFlsHidingAndMaskingInGetSalesEntityCardQueryForMcpChannel(): void
    {
        // Input DTO must NOT expose caller-controlled FLS bypass parameters (S11)
        $inputParams = array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new ReflectionClass(GetSalesEntityCardInput::class))->getConstructor()?->getParameters() ?? [],
        );
        self::assertSame(['entityType', 'entityId'], $inputParams);

        $companyId = UuidV7::generate();
        $dealId = UuidV7::generate();
        $ctx = new OperationContext(
            accountId: SdkUuidV7::fromString(UuidV7::generate()),
            activeCompanyId: SdkUuidV7::fromString($companyId),
            companyMode: 'scoped',
            visibleCompanyIds: [$companyId],
            actorUserId: SdkUuidV7::fromString(UuidV7::generate()),
            activeRoleId: SdkUuidV7::fromString(UuidV7::generate()),
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: null,
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'mcp',
        );

        // 1. Server-side FLS policy resolver inside GetSalesEntityCardQuery
        $query = new GetSalesEntityCardQuery(
            companies: new NullCompanyRepo(),
            contacts: new NullContactRepo(),
            requests: new NullRequestRepo(),
            leads: new NullLeadRepo(),
            deals: new SingleDealRepo($companyId, $dealId),
            flsPolicyResolver: static fn (string $entityType, OperationContext $opCtx): array => [
                'hidden' => ['internal_margin_minor'],
                'masked' => ['amount_minor'],
            ],
        );

        $card = $query->execute(new GetSalesEntityCardInput(
            entityType: 'deal',
            entityId: $dealId,
        ), $ctx);

        self::assertSame('sales.deal', $card->entityType);
        self::assertArrayNotHasKey('internal_margin_minor', $card->fields);
        self::assertSame('***', $card->fields['amount_minor']);
        self::assertSame(['amount_minor'], $card->_fls_masked_fields);

        // 2. End-to-end OperationPipeline flsReadProjector verification on MCP channel
        $root = dirname(__DIR__, 5);
        if (! class_exists(SdkManifestBridge::class)) {
            require_once $root.'/tools/src/Manifest/SdkManifestBridge.php';
        }
        $spec = (new SdkManifestBridge())->reflectOperationClass(GetSalesEntityCardQuery::class);
        $rawQuery = new GetSalesEntityCardQuery(
            companies: new NullCompanyRepo(),
            contacts: new NullContactRepo(),
            requests: new NullRequestRepo(),
            leads: new NullLeadRepo(),
            deals: new SingleDealRepo($companyId, $dealId),
        );
        $fakeDb = new SalesFakePipelineConnection();
        $hooks = new PipelineHooks(
            schemaValidatorFn: static function (array $input, array $schema): void {},
            scopeResolverFn: static fn (OperationRequestEnvelope $env, CompiledOperationSpec $s): ScopeContext => new ScopeContext(
                gucPrefix: 'flexcrm',
                accountId: $ctx->accountId->value,
                incarnation: '1',
                scopeId: $companyId,
                scopeMode: ScopeMode::Scoped,
                visibleScopeIds: [$companyId],
                actorId: $ctx->actorUserId->value,
                activeRoleId: $ctx->activeRoleId?->value,
                searchPath: SchemaSearchPath::from('sales,ext,pg_temp'),
            ),
            tariffGateFn: static function (ScopeContext $scope, CompiledOperationSpec $s): void {},
            permissionGateFn: static function (ScopeContext $scope, CompiledOperationSpec $s, array $input): void {},
            flsWriteGuardFn: static function (ScopeContext $scope, CompiledOperationSpec $s, array $input): void {},
            confirmationGateFn: static function (ScopeContext $scope, CompiledOperationSpec $s, array $input, ?string $ticket): void {},
            rateLimiterFn: static function (ScopeContext $scope, CompiledOperationSpec $s): void {},
            epochFenceVerifierFn: static function (ConnectionInterface $tx, ScopeContext $scope): void {},
            idempotencyFenceFn: static fn (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $s, string $key, string $digest): ?OperationResultEnvelope => null,
            idempotencyStoreFn: static function (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $s, string $key, string $digest, OperationResultEnvelope $res): void {},
            inputHydratorFn: static fn (string $class, array $input): object => new GetSalesEntityCardInput(
                entityType: (string) ($input['entityType'] ?? 'deal'),
                entityId: (string) ($input['entityId'] ?? $dealId),
            ),
            handlerResolverFn: static fn (string $class): object => $rawQuery,
            flsReadProjectorFn: static function (ScopeContext $scope, CompiledOperationSpec $s, array $payload): array {
                $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];
                unset($fields['internal_margin_minor']);
                $fields['amount_minor'] = '***';
                $payload['fields'] = $fields;
                $payload['_fls_masked_fields'] = ['amount_minor'];

                return $payload;
            },
            dirtySetSignalerFn: static function (ScopeContext $scope, CompiledOperationSpec $s): void {},
            monotonicClockNsFn: static fn (): int => hrtime(true),
            contextFactoryFn: static fn (ScopeContext $scope, OperationRequestEnvelope $env, CompiledOperationSpec $s): OperationContext => $ctx,
        );
        $pipeline = new OperationPipeline($hooks, $fakeDb);
        $result = $pipeline->execute($spec, new OperationRequestEnvelope(
            channel: OperationChannel::MCP,
            rawJsonBody: json_encode(['entityType' => 'deal', 'entityId' => $dealId], JSON_THROW_ON_ERROR),
            routeParams: [],
            queryParams: [],
            headers: [],
            traceId: 'trace-fls-card',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
        ));
        self::assertArrayNotHasKey('internal_margin_minor', $result->payload['fields']);
        self::assertSame('***', $result->payload['fields']['amount_minor']);
        self::assertSame(['amount_minor'], $result->payload['_fls_masked_fields']);
        self::assertSame('***', $result->mcpResult['structuredContent']['fields']['amount_minor'] ?? null);
    }

    public function testMigrationEnforcesTimelinePartitionsLeafRevokeAllAndInitPlanRls(): void
    {
        $migration = require dirname(__DIR__, 2).'/src/Infrastructure/Migrations/2026_12_01_000701_polish_sales_schema_and_partitions.php';
        /** @var list<string> $emittedSql */
        $emittedSql = [];
        $conn = $this->createRecordingConnection($emittedSql);

        $upTenant = new ReflectionMethod($migration, 'upTenant');
        $upTenant->invoke($migration, $conn, new RlsPolicyBuilder($conn, 'sales'));

        $joined = implode("\n", $emittedSql);

        // Zero kanban_rank + monthly RANGE partitions + InitPlan flexcrm.* RLS + REVOKE ALL on leaves
        self::assertStringContainsString('DROP COLUMN IF EXISTS kanban_rank', $joined);
        self::assertStringContainsString('PARTITION BY RANGE (occurred_at)', $joined);
        self::assertStringContainsString('PARTITION OF sales.timeline_entries', $joined);
        self::assertStringContainsString('ENABLE ROW LEVEL SECURITY', $joined);
        self::assertStringContainsString('FORCE ROW LEVEL SECURITY', $joined);
        self::assertStringContainsString("current_setting('flexcrm.account_id'", $joined);
        self::assertStringContainsString("current_setting('flexcrm.visible_company_ids'", $joined);
        self::assertStringContainsString("current_setting('flexcrm.org_scope_ltree'", $joined);
        self::assertStringContainsString('REVOKE ALL ON TABLE "sales"."timeline_entries_y', $joined);
        self::assertStringContainsString('UNIQUE (company_id, deal_id, commerce_quote_id)', $joined);
        self::assertStringContainsString('id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7()', $joined);
        self::assertStringContainsString('ADD COLUMN IF NOT EXISTS ogrn text NULL', $joined);
        self::assertDoesNotMatchRegularExpression('/\bapp\.(?:account_id|company_id|visible_company_ids|tenant_id)\b/', $joined);

        // Live PG 19 verification when acceptance DB environment is provisioned
        $host = getenv('DB_HOST');
        $dbName = getenv('DB_DATABASE');
        $runtimePass = getenv('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME');
        $adminUser = getenv('TEST_PGUSERNAME');
        if (is_string($host) && $host !== '' && is_string($dbName) && $dbName !== ''
            && is_string($runtimePass) && $runtimePass !== '' && is_string($adminUser) && $adminUser !== '') {
            $runtimePdo = new PDO(
                sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, (int) (getenv('DB_PORT') ?: 5432), $dbName),
                'crm_core_runtime',
                $runtimePass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $monthLeaf = 'timeline_entries_y'.gmdate('Y').'m'.gmdate('m');
            $ownCompany = '0194f3a0-0002-7000-8000-000000000002';
            $foreignCompany = '0194f3a0-9999-7000-8000-000000000099';
            $runtimePdo->beginTransaction();
            try {
                $runtimePdo->exec("SELECT pg_catalog.set_config('flexcrm.account_id', '0194f3a0-0001-7000-8000-000000000001', true)");
                $runtimePdo->exec("SELECT pg_catalog.set_config('flexcrm.active_company_id', '{$ownCompany}', true)");
                $runtimePdo->exec("SELECT pg_catalog.set_config('flexcrm.company_id', '{$ownCompany}', true)");
                $runtimePdo->exec("SELECT pg_catalog.set_config('flexcrm.visible_company_ids', '{{$ownCompany}}', true)");
                $runtimePdo->exec("SELECT pg_catalog.set_config('flexcrm.org_scope_ltree', 'root.sales', true)");

                // Cross-company SELECT on parent returns 0 rows
                $rows = $runtimePdo->query("SELECT id FROM sales.timeline_entries WHERE company_id = '{$foreignCompany}'")->fetchAll();
                self::assertSame([], $rows);

                // Cross-company INSERT on parent fails with SQLSTATE 42501 RLS violation (S08)
                $runtimePdo->exec('SAVEPOINT sp_cross_company_insert');
                try {
                    $runtimePdo->exec("INSERT INTO sales.timeline_entries (id, company_id, entity_type, entity_id, entry_kind, dept_path) VALUES (pg_catalog.uuidv7(), '{$foreignCompany}', 'sales.deal', pg_catalog.uuidv7(), 'activity.call', 'root.sales'::ext.ltree)");
                    self::fail('Expected SQLSTATE 42501 RLS rejection on cross-company INSERT.');
                } catch (PDOException $e) {
                    self::assertSame('42501', $e->errorInfo[0] ?? $e->getCode());
                } finally {
                    $runtimePdo->exec('ROLLBACK TO SAVEPOINT sp_cross_company_insert');
                }

                // Out-of-scope org_scope_ltree INSERT fails with SQLSTATE 42501 (S08)
                $runtimePdo->exec('SAVEPOINT sp_ltree_insert');
                try {
                    $runtimePdo->exec("INSERT INTO sales.timeline_entries (id, company_id, entity_type, entity_id, entry_kind, dept_path) VALUES (pg_catalog.uuidv7(), '{$ownCompany}', 'sales.deal', pg_catalog.uuidv7(), 'activity.call', 'root.finance'::ext.ltree)");
                    self::fail('Expected SQLSTATE 42501 RLS rejection on out-of-scope org_scope_ltree INSERT.');
                } catch (PDOException $e) {
                    self::assertSame('42501', $e->errorInfo[0] ?? $e->getCode());
                } finally {
                    $runtimePdo->exec('ROLLBACK TO SAVEPOINT sp_ltree_insert');
                }

                // In-scope INSERT succeeds and is visible
                $insertedId = (string) $runtimePdo->query("INSERT INTO sales.timeline_entries (id, company_id, entity_type, entity_id, entry_kind, dept_path) VALUES (pg_catalog.uuidv7(), '{$ownCompany}', 'sales.deal', pg_catalog.uuidv7(), 'activity.call', 'root.sales.team_a'::ext.ltree) RETURNING id")->fetchColumn();
                self::assertNotSame('', $insertedId);

                // Direct SELECT & INSERT on leaf partition from runtime role fail with 42501 permission denied (S09)
                $runtimePdo->exec('SAVEPOINT sp_leaf');
                try {
                    $runtimePdo->query("SELECT count(*) FROM sales.\"{$monthLeaf}\"");
                    self::fail('Expected SQLSTATE 42501 permission denied on direct leaf partition read.');
                } catch (PDOException $e) {
                    self::assertSame('42501', $e->errorInfo[0] ?? $e->getCode());
                } finally {
                    $runtimePdo->exec('ROLLBACK TO SAVEPOINT sp_leaf');
                }

                $runtimePdo->exec('SAVEPOINT sp_leaf_insert');
                try {
                    $runtimePdo->exec("INSERT INTO sales.\"{$monthLeaf}\" (id, company_id, entity_type, entity_id, entry_kind, dept_path) VALUES (pg_catalog.uuidv7(), '{$ownCompany}', 'sales.deal', pg_catalog.uuidv7(), 'activity.call', 'root.sales'::ext.ltree)");
                    self::fail('Expected SQLSTATE 42501 permission denied on direct leaf partition insert.');
                } catch (PDOException $e) {
                    self::assertSame('42501', $e->errorInfo[0] ?? $e->getCode());
                } finally {
                    $runtimePdo->exec('ROLLBACK TO SAVEPOINT sp_leaf_insert');
                }
            } finally {
                if ($runtimePdo->inTransaction()) {
                    $runtimePdo->rollBack();
                }
            }
        }
    }

    /**
     * @param list<string> $log
     */
    private function createRecordingConnection(array &$log): ConnectionInterface
    {
        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('unprepared')->willReturnCallback(static function (string $sql) use (&$log): bool {
            $log[] = $sql;

            return true;
        });
        $conn->method('statement')->willReturnCallback(static function (string $sql) use (&$log): bool {
            $log[] = $sql;

            return true;
        });

        return $conn;
    }
}

final class NullCompanyRepo implements CompanyRepository
{
    public function findById(string $companyId, string $id): ?array { return null; }
    public function findForUpdate(string $companyId, string $id): ?array { return null; }
    public function upsertByIdentifier(string $accountId, string $companyId, string $ownerUserId, string $normalizedType, string $normalizedValue, array $attributes, OperationContext $ctx): array { return ['record' => [], 'created' => false]; }
    public function saveWithVersion(string $companyId, string $id, int $expectedVersion, array $changes): array { return []; }
    public function search(string $companyId, string $query, int $limit = 25, ?string $after = null): array { return []; }
}

final class NullContactRepo implements ContactRepository
{
    public function findById(string $companyId, string $id): ?array { return null; }
    public function findForUpdate(string $companyId, string $id): ?array { return null; }
    public function upsertByIdentifier(string $accountId, string $companyId, string $ownerUserId, string $normalizedType, string $normalizedValue, array $attributes, OperationContext $ctx): array { return ['record' => [], 'created' => false]; }
    public function transferClientCompany(string $companyId, string $contactId, string $newClientCompanyId, int $expectedVersion): array { return []; }
    public function search(string $companyId, string $query, int $limit = 25, ?string $after = null): array { return []; }
}

final class NullRequestRepo implements LeadRequestRepository
{
    public function findById(string $companyId, string $requestId): ?array { return null; }
    public function findForUpdate(string $companyId, string $requestId): ?array { return null; }
    public function create(array $attributes, OperationContext $ctx): array { return []; }
    public function markQualified(string $companyId, string $requestId, int $expectedVersion, array $conversionRefs): array { return []; }
    public function search(string $companyId, ?string $query = null, ?string $status = null, int $limit = 25, ?string $after = null): array { return []; }
}

final class NullLeadRepo implements LeadRepository
{
    public function findById(string $companyId, string $leadId): ?array { return null; }
    public function findForUpdate(string $companyId, string $leadId): ?array { return null; }
    public function create(array $attributes, OperationContext $ctx): array { return []; }
    public function markConverted(string $companyId, string $leadId, int $expectedVersion, string $dealId, string $actorUserId): array { return []; }
    public function search(string $companyId, ?string $query = null, ?string $status = null, int $limit = 25, ?string $after = null): array { return []; }
}

final class SingleDealRepo implements DealRepository
{
    public function __construct(private string $companyId, private string $dealId) {}

    public function findById(string $companyId, string $dealId): ?array
    {
        if ($companyId !== $this->companyId || $dealId !== $this->dealId) {
            return null;
        }

        return [
            'id' => $this->dealId,
            'title' => 'Enterprise Renewal',
            'status' => 'open',
            'amount_minor' => 500_000,
            'amount_currency' => 'RUB',
            'internal_margin_minor' => 120_000,
            'version' => 2,
        ];
    }

    public function findForUpdate(string $companyId, string $dealId): ?array { return $this->findById($companyId, $dealId); }
    public function create(array $attributes, OperationContext $ctx): array { return []; }
    public function saveWithVersion(string $companyId, string $dealId, int $expectedVersion, array $changes): array { return []; }
    public function saveStageTransition(string $companyId, string $dealId, int $expectedVersion, array $changes): array { return []; }
    public function saveQuoteSnapshot(array $snapshot): array { return []; }
    public function publishEvent(\FlexChassis\Kernel\Events\DomainEvent $event, OperationContext $ctx): void {}
    public function search(string $companyId, ?string $query = null, ?string $pipelineId = null, ?string $stageId = null, int $limit = 25, ?string $after = null): array { return []; }
    public function pipelineAnalytics(string $companyId, ?string $pipelineId = null): array { return []; }
}

final class SalesFakePipelineConnection implements ConnectionInterface
{
    public int $level = 0;

    public function table($table, $as = null) { throw new \RuntimeException('Not supported.'); }
    public function raw($value) { throw new \RuntimeException('Not supported.'); }
    public function selectOne($query, $bindings = [], $useReadPdo = true) { return ['binding_ok' => true, 'backend_pid' => 7777]; }
    public function scalar($query, $bindings = [], $useReadPdo = true) { return null; }
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []) { return []; }
    public function selectFromWriteConnection($query, $bindings = []) { return []; }
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []) { return new \EmptyIterator(); }
    public function insert($query, $bindings = []) { return true; }
    public function update($query, $bindings = []) { return 0; }
    public function delete($query, $bindings = []) { return 0; }
    public function statement($query, $bindings = []) { return true; }
    public function affectingStatement($query, $bindings = []) { return 0; }
    public function unprepared($query) { return true; }
    public function prepareBindings(array $bindings) { return $bindings; }
    public function transaction(\Closure $callback, $attempts = 1) { return $callback($this); }
    public function beginTransaction() { ++$this->level; }
    public function commit() { $this->level = max(0, $this->level - 1); }
    public function rollBack($toLevel = null) { $this->level = is_int($toLevel) ? $toLevel : max(0, $this->level - 1); }
    public function transactionLevel() { return $this->level; }
    public function pretend(\Closure $callback) { return []; }
    public function getDatabaseName() { return 'flexcrm_test'; }
}
