<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Workflows;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Application\Dtos\PersonnelCasePreviewInput;
use FlexCrm\Modules\Workflows\Application\Dtos\PreparePersonnelCaseInput;
use FlexCrm\Modules\Workflows\Infrastructure\Queue\PreparePersonnelCaseWorker;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\PreparePersonnelCaseRepository;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;

final class PreparePersonnelCaseTest extends TestCase
{
    private static ?PDO $adminPdo = null;
    private static ?string $testDbName = null;
    private static ?PostgresConnection $db = null;

    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000010';
    private const string ORG_REF = '01950000-0000-7000-8000-000000000020';
    private const string HR_ACTOR_ID = '01950000-0000-7000-8000-000000000100';
    private const string EMP_A_ID = '01950000-0000-7000-8000-000000000101';
    private const string EMP_B_ID = '01950000-0000-7000-8000-000000000102';
    private const string EMP_C_ID = '01950000-0000-7000-8000-000000000103';
    private const string TEMPLATE_REV_ID = '01950000-0000-7000-8000-000000000201';

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 5);
        require_once $root.'/apps/crm/app/Operations/CrmOperationIntentHandler.php';
        require_once $root.'/modules/crm/Workflows/src/Domain/Problems/WorkflowsProblems.php';
        require_once $root.'/modules/crm/Workflows/src/Application/Dtos/PreparePersonnelCaseInput.php';
        require_once $root.'/modules/crm/Workflows/src/Infrastructure/Repositories/PreparePersonnelCaseRepository.php';
        require_once $root.'/modules/crm/Workflows/src/Infrastructure/Queue/PreparePersonnelCaseWorker.php';

        $host = getenv('DB_HOST') ?: 'flexcrm-crmfunc-pg19';
        $port = getenv('DB_PORT') ?: '5432';
        $user = getenv('DB_USERNAME') ?: 'postgres';
        $pass = getenv('DB_PASSWORD') ?: 'postgres';
        $runId = getenv('FLEXCRM_TEST_RUN_ID') ?: bin2hex(random_bytes(4));

        self::$adminPdo = new PDO("pgsql:host={$host};port={$port};dbname=postgres", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $dbName = 'flexcrm_test_f93_'.strtolower(preg_replace('/[^a-z0-9]/i', '', $runId));
        self::$testDbName = $dbName;

        self::$adminPdo->exec("DROP DATABASE IF EXISTS {$dbName}");
        self::$adminPdo->exec("CREATE DATABASE {$dbName} TEMPLATE template_flexcrm_v1");

        $pdo = new PDO("pgsql:host={$host};port={$port};dbname={$dbName}", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        self::$db = new PostgresConnection($pdo, $dbName);

        // Apply F9.1 prerequisite migration if signing_envelopes is not yet present, then F9.3 migration.
        $hasSigning = self::$db->selectOne(
            "SELECT to_regclass('workflows.signing_envelopes') AS rel"
        );
        $root = dirname(__DIR__, 5);
        $rls = new RlsPolicyBuilder(self::$db, 'crm');
        if ($hasSigning === null || $hasSigning->rel === null) {
            $m91 = require $root.'/apps/crm/database/migrations/2026_12_18_001091_expand_signing_envelopes.php';
            $ref91 = new \ReflectionMethod($m91, 'upTenant');
            $ref91->invoke($m91, self::$db, $rls);
        }

        // Execute F9.3 migration directly on the isolated test database connection.
        $m93 = require $root.'/apps/crm/database/migrations/2026_12_18_001093_expand_personnel_batches.php';
        $ref = new \ReflectionMethod($m93, 'upTenant');
        $ref->invoke($m93, self::$db, $rls);
    }

    public static function tearDownAfterClass(): void
    {
        self::$db = null;
        if (self::$adminPdo !== null && self::$testDbName !== null) {
            $dbName = self::$testDbName;
            self::$adminPdo->exec(
                "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$dbName}' AND pid <> pg_backend_pid()"
            );
            self::$adminPdo->exec("DROP DATABASE IF EXISTS {$dbName}");
        }
        self::$adminPdo = null;
    }

    private function setTenantContext(string $role, string $actorId): void
    {
        $db = self::$db;
        self::assertNotNull($db);
        $db->unprepared('RESET ROLE');
        $db->unprepared("SET ROLE {$role}");
        $db->select("SELECT set_config('flexcrm.account_id', ?, false)", [self::ACCOUNT_ID]);
        $db->select("SELECT set_config('flexcrm.company_id', ?, false)", [self::COMPANY_ID]);
        $db->select("SELECT set_config('flexcrm.active_company_id', ?, false)", [self::COMPANY_ID]);
        $db->select("SELECT set_config('flexcrm.visible_company_ids', ?, false)", ['{'.self::COMPANY_ID.'}']);
        $db->select("SELECT set_config('flexcrm.actor_id', ?, false)", [$actorId]);
        $db->select("SELECT set_config('workflows.authorized_personnel_batch_id', '', false)");
    }

    private function createWorkflowInstance(string $employeeId): string
    {
        $db = self::$db;
        self::assertNotNull($db);
        $instanceId = PreparePersonnelCaseRepository::newUuidV7();

        // Insert a minimal workflows.instances row as owner to satisfy FK (company_id, instance_id).
        $db->unprepared('RESET ROLE');
        $defId = $db->selectOne(
            'SELECT id FROM workflows.definitions WHERE company_id = ? LIMIT 1',
            [self::COMPANY_ID],
        );
        if ($defId === null) {
            $newDefId = PreparePersonnelCaseRepository::newUuidV7();
            $newVerId = PreparePersonnelCaseRepository::newUuidV7();
            $db->statement(
                'INSERT INTO workflows.definitions (company_id, id, slug, kind, is_active)
                 VALUES (?, ?, ?, \'dag_workflow\', true)',
                [self::COMPANY_ID, $newDefId, 'personnel-sign-test'],
            );
            $db->statement(
                'INSERT INTO workflows.versions (company_id, id, definition_id, version_no, status, engine, graph_json, graph_hash, validation_digest)
                 VALUES (?, ?, ?, 1, \'published\', \'db_dag\', \'{}\'::jsonb, \'h1\', \'v1\')',
                [self::COMPANY_ID, $newVerId, $newDefId],
            );
            $definitionId = $newDefId;
            $versionId = $newVerId;
        } else {
            $definitionId = (string) $defId->id;
            $verRow = $db->selectOne(
                'SELECT id FROM workflows.versions WHERE company_id = ? AND definition_id = ? LIMIT 1',
                [self::COMPANY_ID, $definitionId],
            );
            $versionId = (string) $verRow->id;
        }

        $db->statement(
            'INSERT INTO workflows.instances (company_id, id, definition_id, version_id, engine, operation_id, input_hash, status, subject_type, subject_id, initiator_id, context_json)
             VALUES (?, ?, ?, ?, \'db_dag\', ?, \'ih1\', \'running\', \'personnel_case\', ?, ?, ?::jsonb)',
            [self::COMPANY_ID, $instanceId, $definitionId, $versionId, 'op-'.$instanceId, $employeeId, self::HR_ACTOR_ID, json_encode(['employeeId' => $employeeId])],
        );

        $this->setTenantContext('crm_core_worker', self::HR_ACTOR_ID);
        return $instanceId;
    }

    public function test_input_validation_and_deterministic_preview(): void
    {
        $repo = new PreparePersonnelCaseRepository();
        $previewInput = new PersonnelCasePreviewInput(
            legalEntityRef: self::ORG_REF,
            effectiveAt: '2026-12-17',
            departmentIds: ['01950000-0000-7000-8000-000000000301'],
            templateRevision: self::TEMPLATE_REV_ID,
            routeVersion: 2,
            dueAt: '2026-12-24T10:00:00+04:00',
        );

        $previewA = $repo->previewAudience(self::COMPANY_ID, $previewInput, [self::EMP_B_ID, self::EMP_A_ID]);
        $previewB = $repo->previewAudience(self::COMPANY_ID, $previewInput, [self::EMP_A_ID, self::EMP_B_ID]);

        self::assertSame(2, $previewA['eligibleCount']);
        self::assertSame($previewA['snapshotRef'], $previewB['snapshotRef']);
        self::assertSame(64, strlen($previewA['audienceDigest']));

        // Reject >50 departments
        $tooMany = [];
        for ($i = 1; $i <= 51; $i++) {
            $tooMany[] = sprintf('01950000-0000-7000-8000-%012d', $i);
        }
        try {
            new PersonnelCasePreviewInput(
                legalEntityRef: self::ORG_REF,
                effectiveAt: '2026-12-17',
                departmentIds: $tooMany,
                templateRevision: self::TEMPLATE_REV_ID,
                routeVersion: 1,
            );
            self::fail('Expected >50 departments to fail with 422.');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
        }

        // Reject unconfirmed batch start
        try {
            new PreparePersonnelCaseInput(
                snapshotRef: $previewA['snapshotRef'],
                templateRevision: self::TEMPLATE_REV_ID,
                routeVersion: 2,
                confirmed: false,
            );
            self::fail('Expected confirmed=false to fail with 422.');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
        }
    }

    public function test_batch_creation_idempotency_resumable_preparation_and_stop_fence(): void
    {
        $db = self::$db;
        self::assertNotNull($db);
        $repo = new PreparePersonnelCaseRepository();
        $worker = new PreparePersonnelCaseWorker($repo);

        $this->setTenantContext('crm_core_runtime', self::HR_ACTOR_ID);

        $snapshotRef = PreparePersonnelCaseRepository::newUuidV7();
        $idemKey = 'f93-batch-'.bin2hex(random_bytes(4));
        $input = new PreparePersonnelCaseInput(
            snapshotRef: $snapshotRef,
            templateRevision: self::TEMPLATE_REV_ID,
            routeVersion: 2,
            confirmed: true,
            legalEntityRef: self::ORG_REF,
            dueAt: '2026-12-24T10:00:00+04:00',
            employeeIds: [self::EMP_A_ID, self::EMP_B_ID, self::EMP_C_ID],
        );

        $created = $repo->createBatch($db, self::COMPANY_ID, self::HR_ACTOR_ID, $idemKey, $input);
        self::assertSame('queued', $created['state']);
        $batchId = $created['batchRef'];

        // Idempotent replay with same key & input returns exact same batchRef
        $replayed = $repo->createBatch($db, self::COMPANY_ID, self::HR_ACTOR_ID, $idemKey, $input);
        self::assertSame($batchId, $replayed['batchRef']);

        // Same key with different snapshotRef -> 409 idempotency_conflict
        try {
            $repo->createBatch(
                $db,
                self::COMPANY_ID,
                self::HR_ACTOR_ID,
                $idemKey,
                new PreparePersonnelCaseInput(
                    snapshotRef: PreparePersonnelCaseRepository::newUuidV7(),
                    templateRevision: self::TEMPLATE_REV_ID,
                    routeVersion: 2,
                    confirmed: true,
                    legalEntityRef: self::ORG_REF,
                    employeeIds: [self::EMP_A_ID],
                ),
            );
            self::fail('Expected idempotency_conflict 409.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
        }

        // Worker prepares first chunk (limit=1) -> only EMP_A created
        $this->setTenantContext('crm_core_worker', self::HR_ACTOR_ID);
        $slice1 = $worker->processBatchSlice(
            db: $db,
            companyId: self::COMPANY_ID,
            batchId: $batchId,
            employeeIds: [self::EMP_A_ID, self::EMP_B_ID, self::EMP_C_ID],
            instanceFactory: fn (string $empId): string => $this->createWorkflowInstance($empId),
            chunkLimit: 1,
        );
        self::assertCount(1, $slice1['prepared']);
        self::assertSame(self::EMP_A_ID, $slice1['prepared'][0]['employeeId']);
        $empACaseId = $slice1['prepared'][0]['caseId'];
        $empAInstanceId = $slice1['prepared'][0]['instanceId'];

        // Resume after crash (limit=1) -> skips EMP_A (keeps original ID), creates EMP_B with distinct instance
        $slice2 = $worker->processBatchSlice(
            db: $db,
            companyId: self::COMPANY_ID,
            batchId: $batchId,
            employeeIds: [self::EMP_A_ID, self::EMP_B_ID, self::EMP_C_ID],
            instanceFactory: fn (string $empId): string => $this->createWorkflowInstance($empId),
            chunkLimit: 1,
        );
        self::assertSame(1, $slice2['skippedExisting']);
        self::assertCount(1, $slice2['prepared']);
        self::assertSame(self::EMP_B_ID, $slice2['prepared'][0]['employeeId']);
        self::assertNotSame($empACaseId, $slice2['prepared'][0]['caseId']);
        self::assertNotSame($empAInstanceId, $slice2['prepared'][0]['instanceId']);

        // Refusal of EMP_A does NOT cancel EMP_B
        $db->update(
            "UPDATE workflows.personnel_cases SET state = 'refused' WHERE company_id = ? AND id = ?",
            [self::COMPANY_ID, $empACaseId],
        );

        // Stop batch under crm_core_runtime -> stale version 99 gives 409, version 1 succeeds
        $this->setTenantContext('crm_core_runtime', self::HR_ACTOR_ID);
        try {
            $repo->stopBatch($db, self::COMPANY_ID, $batchId, 99);
            self::fail('Expected version_conflict 409 on stopBatch.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
        }

        $stopped = $repo->stopBatch($db, self::COMPANY_ID, $batchId, 1);
        self::assertSame('cancel_requested', $stopped['state']);
        self::assertSame(2, $stopped['version']);

        // Worker respects stop fence -> EMP_C is NOT created
        $this->setTenantContext('crm_core_worker', self::HR_ACTOR_ID);
        $slice3 = $worker->processBatchSlice(
            db: $db,
            companyId: self::COMPANY_ID,
            batchId: $batchId,
            employeeIds: [self::EMP_A_ID, self::EMP_B_ID, self::EMP_C_ID],
            instanceFactory: fn (string $empId): string => $this->createWorkflowInstance($empId),
            chunkLimit: 5,
        );
        self::assertTrue($slice3['stopped']);
        self::assertCount(0, $slice3['prepared']);

        // HR reads batch status under crm_core_runtime -> sees aggregate counts (1 refused, 1 prepared)
        $this->setTenantContext('crm_core_runtime', self::HR_ACTOR_ID);
        $status = $repo->readBatch($db, self::COMPANY_ID, $batchId);
        self::assertSame('cancel_requested', $status['state']);
        self::assertSame(1, $status['counts']['refused']);
        self::assertSame(1, $status['counts']['prepared']);
    }

    public function test_employee_personal_draft_isolation_and_lifecycle(): void
    {
        $db = self::$db;
        self::assertNotNull($db);
        $repo = new PreparePersonnelCaseRepository();

        // EMP_A creates and updates own draft under crm_core_runtime
        $this->setTenantContext('crm_core_runtime', self::EMP_A_ID);
        $draftId = PreparePersonnelCaseRepository::newUuidV7();

        $saved1 = $repo->saveDraft(
            db: $db,
            companyId: self::COMPANY_ID,
            actorId: self::EMP_A_ID,
            caseId: $draftId,
            legalEntityRef: self::ORG_REF,
            templateRevision: self::TEMPLATE_REV_ID,
            fields: ['note' => 'Отпуск с 10 января'],
        );
        self::assertSame('draft', $saved1['state']);
        self::assertSame(1, $saved1['version']);

        $saved2 = $repo->saveDraft(
            db: $db,
            companyId: self::COMPANY_ID,
            actorId: self::EMP_A_ID,
            caseId: $draftId,
            legalEntityRef: self::ORG_REF,
            templateRevision: self::TEMPLATE_REV_ID,
            fields: ['note' => 'Отпуск с 12 января'],
            expectedVersion: 1,
        );
        self::assertSame(2, $saved2['version']);

        // EMP_A reads own draft back
        $readOwn = $repo->readCase($db, self::COMPANY_ID, self::EMP_A_ID, $draftId);
        self::assertSame('draft', $readOwn['state']);
        self::assertContains('cancel_draft', $readOwn['availableActions']);

        // EMP_B cannot read EMP_A's draft (RLS hides it -> 404)
        $this->setTenantContext('crm_core_runtime', self::EMP_B_ID);
        try {
            $repo->readCase($db, self::COMPANY_ID, self::EMP_B_ID, $draftId);
            self::fail('Expected 404 when EMP_B reads EMP_A draft.');
        } catch (DomainProblem $e) {
            self::assertSame(404, $e->httpStatus());
        }

        // EMP_A cancels own draft -> version 3, state cancelled
        $this->setTenantContext('crm_core_runtime', self::EMP_A_ID);
        $cancelled = $repo->decideDraft($db, self::COMPANY_ID, self::EMP_A_ID, $draftId, 'cancel', 2);
        self::assertSame('cancelled', $cancelled['state']);
        self::assertSame(3, $cancelled['version']);

        // Second decision on cancelled draft -> 409
        try {
            $repo->decideDraft($db, self::COMPANY_ID, self::EMP_A_ID, $draftId, 'confirm', 3);
            self::fail('Expected 409 on already cancelled draft.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
        }
    }
}
