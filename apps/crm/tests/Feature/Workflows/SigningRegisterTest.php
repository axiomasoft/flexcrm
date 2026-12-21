<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Workflows;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Application\Actions\RegisterSigningEnvelopeInput;
use FlexCrm\Modules\Workflows\Application\Queries\ExportSigningRegistryInput;
use FlexCrm\Modules\Workflows\Application\Queries\ReadSigningRegistryInput;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\SigningRegisterRepository;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;

final class SigningRegisterTest extends TestCase
{
    private ?PDO $adminPdo = null;
    private ?PostgresConnection $db = null;
    private string $dbName = '';
    private string $companyA = '00000000-0000-7000-8000-00000000a001';
    private string $companyB = '00000000-0000-7000-8000-00000000b002';
    private string $accountId = '00000000-0000-7000-8000-000000000001';
    private string $actor1 = '00000000-0000-7000-8000-000000000101';
    private string $actor2 = '00000000-0000-7000-8000-000000000102';
    private string $actor3 = '00000000-0000-7000-8000-000000000103';
    private string $legalEntityA = '00000000-0000-7000-8000-00000000e001';
    private string $legalEntityB = '00000000-0000-7000-8000-00000000e002';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $root = dirname(__DIR__, 5);
        require_once $root . '/modules/crm/Workflows/src/Domain/Problems/WorkflowsProblems.php';
        require_once $root . '/modules/crm/Workflows/src/Infrastructure/Repositories/SigningRegisterRepository.php';
        require_once $root . '/modules/crm/Workflows/src/Application/Queries/ReadSigningRegistryQuery.php';
        require_once $root . '/modules/crm/Workflows/src/Application/Queries/ExportSigningRegistryQuery.php';
        require_once $root . '/modules/crm/Workflows/src/Application/Actions/RegisterSigningEnvelopeAction.php';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $host = getenv('FLEXCRM_PG_HOST') ?: 'flexcrm-crmfunc-pg19';
        $port = getenv('FLEXCRM_PG_PORT') ?: '5432';
        $user = getenv('FLEXCRM_PG_SUPERUSER') ?: 'postgres';
        $pass = getenv('FLEXCRM_PG_PASSWORD') ?: 'postgres';
        $template = getenv('FLEXCRM_PG_TEMPLATE') ?: 'template_flexcrm_v1';

        $this->adminPdo = new PDO(
            "pgsql:host={$host};port={$port};dbname=postgres",
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        $runId = getenv('FLEXCRM_TEST_RUN_ID') ?: bin2hex(random_bytes(4));
        $this->dbName = 'flexcrm_test_f96_' . strtolower($runId) . '_' . bin2hex(random_bytes(3));

        $this->adminPdo->exec("CREATE DATABASE {$this->dbName} TEMPLATE {$template}");

        $pdo = new PDO(
            "pgsql:host={$host};port={$port};dbname={$this->dbName}",
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->db = new PostgresConnection($pdo, $this->dbName);

        $this->applySigningMigrations();
    }

    protected function tearDown(): void
    {
        $this->db = null;
        if ($this->adminPdo !== null && $this->dbName !== '') {
            $this->adminPdo->exec(
                "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$this->dbName}' AND pid <> pg_backend_pid()",
            );
            $this->adminPdo->exec("DROP DATABASE IF EXISTS {$this->dbName}");
        }
        $this->adminPdo = null;
        parent::tearDown();
    }

    public function test_sequential_registration_idempotency_and_no_reuse_of_cancelled_numbers(): void
    {
        $repo = new SigningRegisterRepository();
        $env1 = $this->seedEnvelope($this->companyA, $this->legalEntityA, 'contract', 'ready', [$this->actor1]);
        $env2 = $this->seedEnvelope($this->companyA, $this->legalEntityA, 'contract', 'pending', [$this->actor1]);
        $env3 = $this->seedEnvelope($this->companyA, $this->legalEntityA, 'contract', 'draft', [$this->actor1]);

        $r1 = $this->runAsRuntime($this->companyA, function () use ($repo, $env1): array {
            return $repo->registerEnvelope($this->db, $this->companyA, $env1, 'CONTRACT', 1, 'idem-1');
        });
        $r2 = $this->runAsRuntime($this->companyA, function () use ($repo, $env2): array {
            return $repo->registerEnvelope($this->db, $this->companyA, $env2, 'CONTRACT', 1, 'idem-2');
        });

        self::assertSame(1, $r1['registrationNumber']);
        self::assertSame(2, $r2['registrationNumber']);
        self::assertSame($this->legalEntityA, $r1['registrationScopeId']);
        self::assertSame('CONTRACT', $r1['series']);
        self::assertSame(2, $r1['version']);

        // Idempotent retry on env1 preserves the same registration number.
        $r1Retry = $this->runAsRuntime($this->companyA, function () use ($repo, $env1): array {
            return $repo->registerEnvelope($this->db, $this->companyA, $env1, 'CONTRACT', 1, 'idem-1');
        });
        self::assertSame(1, $r1Retry['registrationNumber']);
        self::assertSame($r1['registeredAt'], $r1Retry['registeredAt']);

        // Cancel env2; its number (2) must NOT be reused by env3.
        $this->db->statement(
            "UPDATE workflows.signing_envelopes SET state = 'cancelled' WHERE company_id = :c AND id = :id",
            ['c' => $this->companyA, 'id' => $env2],
        );

        $r3 = $this->runAsRuntime($this->companyA, function () use ($repo, $env3): array {
            return $repo->registerEnvelope($this->db, $this->companyA, $env3, 'CONTRACT', 1, 'idem-3');
        });
        self::assertSame(3, $r3['registrationNumber']);

        // Verify signing state was not mutated by registration.
        $state3 = $this->db->selectOne(
            'SELECT state FROM workflows.signing_envelopes WHERE company_id = :c AND id = :id',
            ['c' => $this->companyA, 'id' => $env3],
        );
        self::assertSame('draft', $state3->state);
    }

    public function test_separate_series_for_contract_vs_personnel_and_scope_override_rejected(): void
    {
        // DTO must reject registrationScopeId override.
        try {
            new RegisterSigningEnvelopeInput(
                id: '00000000-0000-7000-8000-000000000099',
                series: 'CONTRACT',
                expectedVersion: 1,
                registrationScopeId: $this->legalEntityB,
            );
            self::fail('Expected registrationScopeId override to throw DomainProblem.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }

        $repo = new SigningRegisterRepository();
        $contractEnv = $this->seedEnvelope($this->companyA, $this->legalEntityA, 'contract', 'ready', [$this->actor1]);
        $hrEnv = $this->seedEnvelope($this->companyA, $this->legalEntityA, 'personnel_case', 'ready', [$this->actor1]);

        // HR series on contract envelope -> 422.
        try {
            $this->runAsRuntime($this->companyA, function () use ($repo, $contractEnv): void {
                $repo->registerEnvelope($this->db, $this->companyA, $contractEnv, 'HR', 1, 'idem-bad-1');
            });
            self::fail('Expected HR series on contract to fail with 422.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }

        // CONTRACT series on personnel_case envelope -> 422.
        try {
            $this->runAsRuntime($this->companyA, function () use ($repo, $hrEnv): void {
                $repo->registerEnvelope($this->db, $this->companyA, $hrEnv, 'CONTRACT', 1, 'idem-bad-2');
            });
            self::fail('Expected CONTRACT series on personnel_case to fail with 422.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }

        // Valid HR series on personnel_case succeeds with its own sequence starting at 1.
        $hrReceipt = $this->runAsRuntime($this->companyA, function () use ($repo, $hrEnv): array {
            return $repo->registerEnvelope($this->db, $this->companyA, $hrEnv, 'HR', 1, 'idem-hr-1');
        });
        self::assertSame('HR', $hrReceipt['series']);
        self::assertSame(1, $hrReceipt['registrationNumber']);
    }

    public function test_register_view_separates_registered_from_unregistered_and_enforces_scopes(): void
    {
        $repo = new SigningRegisterRepository();
        $envOwnReg = $this->seedEnvelope($this->companyA, $this->legalEntityA, 'contract', 'ready', [$this->actor1]);
        $envDeptReg = $this->seedEnvelope($this->companyA, $this->legalEntityA, 'contract', 'ready', [$this->actor2]);
        $envOtherReg = $this->seedEnvelope($this->companyA, $this->legalEntityA, 'contract', 'ready', [$this->actor3]);
        $envUnreg = $this->seedEnvelope($this->companyA, $this->legalEntityA, 'contract', 'draft', [$this->actor1]);

        $this->runAsRuntime($this->companyA, function () use ($repo, $envOwnReg, $envDeptReg, $envOtherReg): void {
            $repo->registerEnvelope($this->db, $this->companyA, $envOwnReg, 'CONTRACT', 1, 'reg-1');
            $repo->registerEnvelope($this->db, $this->companyA, $envDeptReg, 'CONTRACT', 1, 'reg-2');
            $repo->registerEnvelope($this->db, $this->companyA, $envOtherReg, 'CONTRACT', 1, 'reg-3');
        });

        // Scope = own: sees only envOwnReg in registered view.
        $ownPage = $this->runAsRuntime($this->companyA, fn (): array => $repo->listRegistry(
            db: $this->db,
            companyId: $this->companyA,
            actorId: $this->actor1,
            scope: 'own',
            registration: 'registered',
            filters: [],
            cursor: null,
            limit: 25,
        ));
        self::assertSame(1, $ownPage['count']);
        self::assertCount(1, $ownPage['items']);
        self::assertSame($envOwnReg, $ownPage['items'][0]['id']);

        // Scope = department (actor1 + actor2): sees 2 registered envelopes.
        $deptPage = $this->runAsRuntime($this->companyA, fn (): array => $repo->listRegistry(
            db: $this->db,
            companyId: $this->companyA,
            actorId: $this->actor1,
            scope: 'department',
            registration: 'registered',
            filters: [],
            cursor: null,
            limit: 25,
            departmentMemberIds: [$this->actor1, $this->actor2],
        ));
        self::assertSame(2, $deptPage['count']);
        self::assertCount(2, $deptPage['items']);

        // Scope = all: sees all 3 registered envelopes, NOT the unregistered one.
        $allPage = $this->runAsRuntime($this->companyA, fn (): array => $repo->listRegistry(
            db: $this->db,
            companyId: $this->companyA,
            actorId: $this->actor1,
            scope: 'all',
            registration: 'registered',
            filters: [],
            cursor: null,
            limit: 2,
        ));
        self::assertSame(3, $allPage['count']);
        self::assertCount(2, $allPage['items']);
        self::assertNotNull($allPage['nextCursor']);

        // Unregistered view shows only envUnreg.
        $unregPage = $this->runAsRuntime($this->companyA, fn (): array => $repo->listRegistry(
            db: $this->db,
            companyId: $this->companyA,
            actorId: $this->actor1,
            scope: 'all',
            registration: 'unregistered',
            filters: [],
            cursor: null,
            limit: 25,
        ));
        self::assertSame(1, $unregPage['count']);
        self::assertSame($envUnreg, $unregPage['items'][0]['id']);
        self::assertNull($unregPage['items'][0]['registrationNumber']);

        // Tenant-bound cursor from companyA must be rejected when used in companyB.
        try {
            $this->runAsRuntime($this->companyB, fn (): array => $repo->listRegistry(
                db: $this->db,
                companyId: $this->companyB,
                actorId: $this->actor1,
                scope: 'all',
                registration: 'registered',
                filters: [],
                cursor: $allPage['nextCursor'],
                limit: 25,
            ));
            self::fail('Expected cross-tenant cursor to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }
    }

    public function test_csv_export_enforces_column_allowlist_scope_and_rls_isolation(): void
    {
        // Forbidden columns (digest, receiptRef, downloadUrl) must be rejected.
        try {
            new ExportSigningRegistryInput(scope: 'own', columns: ['series', 'digest']);
            self::fail('Expected forbidden column digest to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }

        $repo = new SigningRegisterRepository();
        $envA = $this->seedEnvelope($this->companyA, $this->legalEntityA, 'contract', 'complete', [$this->actor1]);
        $this->runAsRuntime($this->companyA, function () use ($repo, $envA): void {
            $repo->registerEnvelope($this->db, $this->companyA, $envA, 'CONTRACT', 1, 'exp-1');
        });

        $csvA = $this->runAsRuntime($this->companyA, fn (): string => $repo->exportRegistryCsv(
            db: $this->db,
            companyId: $this->companyA,
            actorId: $this->actor1,
            scope: 'own',
            registration: 'registered',
            filters: [],
            columns: ['series', 'registrationNumber', 'state'],
        ));
        self::assertStringContainsString("series,registrationNumber,state\r\n", $csvA);
        self::assertStringContainsString("CONTRACT,1,complete\r\n", $csvA);

        // Cross-tenant RLS isolation: companyB sees 0 rows in workflows.signing_register.
        $csvB = $this->runAsRuntime($this->companyB, fn (): string => $repo->exportRegistryCsv(
            db: $this->db,
            companyId: $this->companyB,
            actorId: $this->actor1,
            scope: 'all',
            registration: 'registered',
            filters: [],
            columns: ['series', 'registrationNumber'],
        ));
        self::assertSame("series,registrationNumber\r\n", $csvB);

        // Cross-tenant registration attempt returns 404.
        try {
            $this->runAsRuntime($this->companyB, function () use ($repo, $envA): void {
                $repo->registerEnvelope($this->db, $this->companyB, $envA, 'CONTRACT', 1, 'cross-1');
            });
            self::fail('Expected cross-tenant registration to return 404.');
        } catch (DomainProblem $problem) {
            self::assertSame(404, $problem->httpStatus());
        }

        // Validate ReadSigningRegistryInput rejects invalid scope.
        try {
            new ReadSigningRegistryInput(scope: 'invalid');
            self::fail('Expected invalid scope to throw DomainProblem.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }
    }

    private function applySigningMigrations(): void
    {
        $root = dirname(__DIR__, 5);
        $rls = new RlsPolicyBuilder($this->db, 'crm');

        foreach ([
            $root . '/apps/crm/database/migrations/2026_12_18_001091_expand_signing_envelopes.php',
            $root . '/apps/crm/database/migrations/2026_12_18_001096_create_signing_register_view.php',
        ] as $path) {
            $migration = require $path;
            $ref = new \ReflectionMethod($migration, 'upTenant');
            $this->db->transaction(function () use ($migration, $ref, $rls): void {
                $this->db->statement('SET LOCAL ROLE crm_core_owner');
                $ref->invoke($migration, $this->db, $rls);
            });
        }
    }

    /**
     * @param list<string> $partyActorIds
     */
    private function seedEnvelope(
        string $companyId,
        string $legalEntityRef,
        string $subjectType,
        string $state,
        array $partyActorIds,
    ): string {
        $definitionId = $this->uuid();
        $versionId = $this->uuid();
        $instanceId = $this->uuid();
        $envelopeId = $this->uuid();
        $subjectId = $this->uuid();
        $nodeId = $this->uuid();
        $revisionId = $this->uuid();
        $operationId = $this->uuid();
        $digestHex = str_repeat('ab', 32);

        $this->db->statement(
            "INSERT INTO workflows.definitions (company_id, id, slug, kind, is_active) VALUES (:company_id, :id, :slug, 'dag_workflow', true)",
            ['company_id' => $companyId, 'id' => $definitionId, 'slug' => 'signing-' . $definitionId],
        );
        $this->db->statement(
            "INSERT INTO workflows.versions (company_id, id, definition_id, version_no, status, engine, graph_json, graph_hash, validation_digest) VALUES (:company_id, :id, :def_id, 1, 'published', 'db_dag', '{}'::jsonb, 'h1', 'v1')",
            ['company_id' => $companyId, 'id' => $versionId, 'def_id' => $definitionId],
        );
        $this->db->statement(
            "INSERT INTO workflows.instances (company_id, id, definition_id, version_id, engine, operation_id, input_hash, status, subject_type, subject_id, initiator_id, context_json)
             VALUES (:company_id, :id, :def_id, :ver_id, 'db_dag', :op_id, 'ih1', 'running', :subject_type, :subject_id, :initiator_id, '{}'::jsonb)",
            [
                'company_id' => $companyId,
                'id' => $instanceId,
                'def_id' => $definitionId,
                'ver_id' => $versionId,
                'op_id' => 'op-' . $instanceId,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'initiator_id' => $this->actor1,
            ],
        );

        $this->db->statement(
            "INSERT INTO workflows.signing_envelopes
                (company_id, id, instance_id, route_version, legal_entity_ref, subject_type, subject_id, node_id, revision_kind, revision_id, digest, state, operation_id)
             VALUES
                (:company_id, :id, :instance_id, 1, :legal_entity_ref, :subject_type, :subject_id, :node_id, 'file', :revision_id, decode(:digest_hex, 'hex'), :state, :operation_id)",
            [
                'company_id' => $companyId,
                'id' => $envelopeId,
                'instance_id' => $instanceId,
                'legal_entity_ref' => $legalEntityRef,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'node_id' => $nodeId,
                'revision_id' => $revisionId,
                'digest_hex' => $digestHex,
                'state' => $state,
                'operation_id' => $operationId,
            ],
        );

        foreach ($partyActorIds as $idx => $actorId) {
            $this->db->statement(
                "INSERT INTO workflows.signing_parties (company_id, id, envelope_id, ordinal, identity_ref, authority_ref, required, state)
                 VALUES (:company_id, :id, :envelope_id, :ordinal, :identity_ref, 'signer', true, 'ready')",
                [
                    'company_id' => $companyId,
                    'id' => $this->uuid(),
                    'envelope_id' => $envelopeId,
                    'ordinal' => $idx + 1,
                    'identity_ref' => $actorId,
                ],
            );
        }

        return $envelopeId;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function runAsRuntime(string $companyId, callable $callback): mixed
    {
        return $this->db->transaction(function () use ($companyId, $callback): mixed {
            $this->db->statement('SET LOCAL ROLE crm_core_runtime');
            $this->db->statement("SELECT set_config('flexcrm.account_id', :account_id, true)", ['account_id' => $this->accountId]);
            $this->db->statement("SELECT set_config('flexcrm.active_company_id', :company_id, true)", ['company_id' => $companyId]);
            $this->db->statement("SELECT set_config('flexcrm.company_id', :company_id, true)", ['company_id' => $companyId]);
            $this->db->statement("SELECT set_config('flexcrm.visible_company_ids', :visible, true)", ['visible' => '{' . $companyId . '}']);
            $this->db->statement("SELECT set_config('flexcrm.actor_id', :actor_id, true)", ['actor_id' => $this->actor1]);

            return $callback();
        });
    }

    private function uuid(): string
    {
        $row = $this->db->selectOne('SELECT pg_catalog.uuidv7()::text AS u');
        return (string) $row->u;
    }
}
