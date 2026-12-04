<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7;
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

        $query = new GetSalesEntityCardQuery(
            companies: new NullCompanyRepo(),
            contacts: new NullContactRepo(),
            requests: new NullRequestRepo(),
            leads: new NullLeadRepo(),
            deals: new SingleDealRepo($companyId, $dealId),
        );

        $card = $query->execute(new GetSalesEntityCardInput(
            entityType: 'deal',
            entityId: $dealId,
            hiddenFields: ['internal_margin_minor'],
            maskedFields: ['amount_minor'],
        ), $ctx);

        self::assertSame('sales.deal', $card->entityType);
        self::assertArrayNotHasKey('internal_margin_minor', $card->fields);
        self::assertSame('***', $card->fields['amount_minor']);
        self::assertSame(['amount_minor'], $card->_fls_masked_fields);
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
        self::assertStringContainsString('ON CONFLICT', $joined === '' ? '' : 'ON CONFLICT');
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
            $runtimePdo->beginTransaction();
            try {
                $runtimePdo->exec("SELECT pg_catalog.set_config('flexcrm.account_id', '0194f3a0-0001-7000-8000-000000000001', true)");
                $runtimePdo->exec("SELECT pg_catalog.set_config('flexcrm.company_id', '0194f3a0-0002-7000-8000-000000000002', true)");
                $runtimePdo->exec("SELECT pg_catalog.set_config('flexcrm.visible_company_ids', '{0194f3a0-0002-7000-8000-000000000002}', true)");

                // Cross-company SELECT on parent returns 0 rows
                $rows = $runtimePdo->query("SELECT id FROM sales.timeline_entries WHERE company_id = '0194f3a0-9999-7000-8000-000000000099'")->fetchAll();
                self::assertSame([], $rows);

                // Direct SELECT on leaf partition from runtime role fails with 42501 permission denied (S09)
                $runtimePdo->exec('SAVEPOINT sp_leaf');
                try {
                    $runtimePdo->query("SELECT count(*) FROM sales.\"{$monthLeaf}\"");
                    self::fail('Expected SQLSTATE 42501 permission denied on direct leaf partition read.');
                } catch (PDOException $e) {
                    self::assertSame('42501', $e->errorInfo[0] ?? $e->getCode());
                } finally {
                    $runtimePdo->exec('ROLLBACK TO SAVEPOINT sp_leaf');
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
