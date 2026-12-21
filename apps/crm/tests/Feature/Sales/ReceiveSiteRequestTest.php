<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Sales;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Application\Actions\ReceiveSiteRequestAction;
use FlexCrm\Modules\Sales\Application\Dtos\ReceiveSiteRequestInput;
use FlexCrm\Modules\Sales\Infrastructure\Repositories\ReceiveSiteRequestRepository;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;

final class ReceiveSiteRequestTest extends TestCase
{
    private static ?PostgresConnection $db = null;
    private static string $rootDir = '';

    private string $accountId = '01950000-0000-7000-8000-000000000801';
    private string $companyId = '01950000-0000-7000-8000-000000000811';
    private string $actorId = '01950000-0000-7000-8000-000000000821';
    private string $pipelineId = '01950000-0000-7000-8000-000000000861';
    private string $stageId = '01950000-0000-7000-8000-000000000862';

    public static function setUpBeforeClass(): void
    {
        if (is_file('/opt/flexcrm/apps/crm/vendor/autoload.php')) {
            require_once '/opt/flexcrm/apps/crm/vendor/autoload.php';
        }
        self::$rootDir = dirname(__DIR__, 5);
        spl_autoload_register(static function (string $class): void {
            $prefix = 'FlexCrm\\Modules\\Sales\\';
            if (str_starts_with($class, $prefix)) {
                $file = self::$rootDir.'/modules/crm/Sales/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });

        $host = getenv('DB_HOST') ?: 'flexcrm-crmfunc-pg19';
        $port = getenv('DB_PORT') ?: '5432';
        $database = getenv('DB_DATABASE') ?: 'template_flexcrm_v1';
        $user = getenv('DB_USERNAME') ?: 'postgres';
        $password = getenv('DB_PASSWORD') ?: 'postgres';

        $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $database), $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        self::$db = new PostgresConnection($pdo, $database, '', ['driver' => 'pgsql']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertNotNull(self::$db);
        self::$db->unprepared('RESET ROLE;');
        self::$db->unprepared("SELECT set_config('flexcrm.company_mode', 'system', false);");

        $hasV2 = (bool) self::$db->scalar("SELECT pg_catalog.to_regclass('sales.requests') IS NOT NULL");
        $requestsTable = $hasV2 ? 'sales.requests' : 'crm.crm_requests';
        $idempTable = $hasV2 ? 'sales.idempotency_keys' : 'crm.crm_idempotency_keys';
        $pipelinesTable = $hasV2 ? 'sales.pipelines' : 'crm.crm_pipelines';
        $stagesTable = $hasV2 ? 'sales.stages' : 'crm.crm_stages';

        self::$db->delete("DELETE FROM {$requestsTable} WHERE company_id = ?::uuid", [$this->companyId]);
        self::$db->delete("DELETE FROM {$idempTable} WHERE company_id = ?::uuid", [$this->companyId]);
        self::$db->delete("DELETE FROM {$stagesTable} WHERE company_id = ?::uuid", [$this->companyId]);
        self::$db->delete("DELETE FROM {$pipelinesTable} WHERE company_id = ?::uuid", [$this->companyId]);

        self::$db->insert(
            "INSERT INTO {$pipelinesTable} (id, company_id, entity_type, code, name, is_default) VALUES (?::uuid, ?::uuid, 'request', 'request_default', 'Default', true)",
            [$this->pipelineId, $this->companyId],
        );
        self::$db->insert(
            "INSERT INTO {$stagesTable} (id, company_id, pipeline_id, code, name, semantics, sort_order, win_probability, default_forecast_category) VALUES (?::uuid, ?::uuid, ?::uuid, 'new', 'New', 'open', 1, 10, 'pipeline')",
            [$this->stageId, $this->companyId, $this->pipelineId],
        );

        $this->setRuntimeScope($this->companyId);
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            self::$db->unprepared('RESET ROLE;');
        }
        parent::tearDown();
    }

    public function testReceiveIdempotentAndPostTtlReconciliationByPreallocatedUuid(): void
    {
        $db = self::$db;
        self::assertNotNull($db);

        $action = new ReceiveSiteRequestAction(new ReceiveSiteRequestRepository($db));
        $requestId = '01950000-0000-7000-8000-000000000951';
        $operationId = '01950000-0000-7000-8000-000000000952';
        $sourceRef = 'sites:01950000-0000-7000-8000-000000000901:01950000-0000-7000-8000-000000000999';

        $input = new ReceiveSiteRequestInput(
            companyId: $this->companyId,
            requestId: $requestId,
            operationId: $operationId,
            sourceRef: $sourceRef,
            title: 'Site inquiry from Alice',
            projectedFields: [
                'contact_name' => 'Alice',
                'contact_email' => 'alice@example.test',
                'internal_employee_flag' => 'must-be-dropped',
            ],
            consent: ['processingAccepted' => true, 'processingVersion' => 'proc-v1'],
            duplicatePolicy: 'merge',
            assigneeQueueRef: 'queue:sales-inbound',
            pipelineId: $this->pipelineId,
            actorId: $this->actorId,
        );

        // 1. First receive creates Sales request with exact pre-allocated UUID
        $res1 = $action->receive($input, $db);
        self::assertFalse($res1['replayed']);
        self::assertSame($requestId, $res1['requestId']);
        self::assertSame($this->pipelineId, $res1['pipelineId']);
        self::assertSame($this->stageId, $res1['stageId']);

        // 2. Replay under active idempotency journal -> same requestId, replayed=true
        $res2 = $action->receive($input, $db);
        self::assertTrue($res2['replayed']);
        self::assertSame($requestId, $res2['requestId']);

        // 3. Same operationId with different payload -> 409 idempotency_key_conflict
        $conflictInput = new ReceiveSiteRequestInput(
            companyId: $this->companyId,
            requestId: $requestId,
            operationId: $operationId,
            sourceRef: $sourceRef,
            title: 'Tampered title',
            projectedFields: ['contact_name' => 'Mallory'],
            consent: ['processingAccepted' => true],
            pipelineId: $this->pipelineId,
            actorId: $this->actorId,
        );
        try {
            $action->receive($conflictInput, $db);
            self::fail('Expected 409 idempotency_key_conflict.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('sales.idempotency_key_conflict', $e->errorCode);
        }

        // 4. Simulate idempotency key TTL expiry -> reconcile by pre-allocated UUID & sourceRef without allocating new ID
        $hasV2 = (bool) $db->scalar("SELECT pg_catalog.to_regclass('sales.requests') IS NOT NULL");
        $idempTable = $hasV2 ? 'sales.idempotency_keys' : 'crm.crm_idempotency_keys';
        $db->update(
            "UPDATE {$idempTable} SET expires_at = pg_catalog.clock_timestamp() - interval '1 hour' WHERE company_id = ?::uuid",
            [$this->companyId],
        );

        $res3 = $action->receive($input, $db);
        self::assertTrue($res3['replayed']);
        self::assertSame('reconciled', $res3['duplicateAction']);
        self::assertSame($requestId, $res3['requestId']);

        // 5. Post-TTL with same requestId but mismatched sourceRef -> 409 request_source_conflict
        $db->update(
            "UPDATE {$idempTable} SET expires_at = pg_catalog.clock_timestamp() - interval '1 hour' WHERE company_id = ?::uuid",
            [$this->companyId],
        );
        $mismatchSource = new ReceiveSiteRequestInput(
            companyId: $this->companyId,
            requestId: $requestId,
            operationId: '01950000-0000-7000-8000-000000000953',
            sourceRef: 'sites:other:other',
            title: 'Other source',
            projectedFields: ['contact_name' => 'Other'],
            consent: ['processingAccepted' => true],
            pipelineId: $this->pipelineId,
            actorId: $this->actorId,
        );
        try {
            $action->receive($mismatchSource, $db);
            self::fail('Expected 409 request_source_conflict.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('sales.request_source_conflict', $e->errorCode);
        }
    }

    private function setRuntimeScope(string $companyId): void
    {
        self::assertNotNull(self::$db);
        self::$db->unprepared('RESET ROLE;');
        self::$db->unprepared("SELECT set_config('flexcrm.account_id', '{$this->accountId}', false);");
        self::$db->unprepared("SELECT set_config('flexcrm.company_id', '{$companyId}', false);");
        self::$db->unprepared("SELECT set_config('flexcrm.active_company_id', '{$companyId}', false);");
        self::$db->unprepared("SELECT set_config('flexcrm.visible_company_ids', '{{$companyId}}', false);");
        self::$db->unprepared("SELECT set_config('flexcrm.company_mode', 'company', false);");
        self::$db->unprepared('SET ROLE crm_core_runtime;');
    }
}
