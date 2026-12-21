<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Workflows;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Application\Actions\ReceiveSimulatedSigningReceiptAction;
use FlexCrm\Modules\Workflows\Application\Dtos\AdvanceSigningPartyInput;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\AdvanceSigningPartyRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\ReconcileSigningAttemptRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;

final class ReconcileSigningAttemptTest extends TestCase
{
    private ?PDO $adminPdo = null;
    private ?PostgresConnection $db = null;
    private string $dbName = '';
    private string $companyA = '00000000-0000-7000-8000-00000000a001';
    private string $companyB = '00000000-0000-7000-8000-00000000b002';
    private string $accountId = '00000000-0000-7000-8000-000000000001';
    private string $actor1 = '00000000-0000-7000-8000-000000000101';
    private string $legalEntityA = '00000000-0000-7000-8000-00000000e001';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $root = dirname(__DIR__, 5);
        require_once $root . '/modules/crm/Workflows/src/Domain/Problems/WorkflowsProblems.php';
        require_once $root . '/modules/crm/Workflows/src/Application/Dtos/AdvanceSigningPartyInput.php';
        require_once $root . '/modules/crm/Workflows/src/Application/Dtos/ReconcileSigningAttemptInput.php';
        require_once $root . '/modules/crm/Workflows/src/Infrastructure/Repositories/AdvanceSigningPartyRepository.php';
        require_once $root . '/modules/crm/Workflows/src/Infrastructure/Repositories/ReconcileSigningAttemptRepository.php';
        require_once $root . '/modules/crm/Workflows/src/Application/Actions/ReceiveSimulatedSigningReceiptAction.php';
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
        $this->dbName = 'flexcrm_test_f94_' . strtolower($runId) . '_' . bin2hex(random_bytes(3));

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

    private function applySigningMigrations(): void
    {
        assert($this->db !== null);
        $base = dirname(__DIR__, 3) . '/database/migrations/';
        foreach ([
            '2026_12_18_001091_expand_signing_envelopes.php',
            '2026_12_18_001092_expand_signing_attempts.php',
        ] as $file) {
            $mig = require $base . $file;
            $ref = new \ReflectionMethod($mig, 'upTenant');
            $this->db->unprepared('SET ROLE crm_core_owner');
            try {
                $ref->invoke($mig, $this->db, new RlsPolicyBuilder($this->db, 'crm'));
            } finally {
                $this->db->unprepared('RESET ROLE');
            }
        }
    }

    private function withRoleScope(string $role, string $companyId, string $actorId, callable $fn): mixed
    {
        assert($this->db !== null);
        return $this->db->transaction(function (Connection $db) use ($role, $companyId, $actorId, $fn) {
            $db->unprepared("SET LOCAL ROLE {$role}");
            $db->statement("SELECT set_config('flexcrm.account_id', ?, true)", [$this->accountId]);
            $db->statement("SELECT set_config('flexcrm.active_company_id', ?, true)", [$companyId]);
            $db->statement("SELECT set_config('flexcrm.company_id', ?, true)", [$companyId]);
            $db->statement("SELECT set_config('flexcrm.visible_company_ids', ?, true)", ['{' . $companyId . '}']);
            $db->statement("SELECT set_config('flexcrm.actor_id', ?, true)", [$actorId]);
            $db->statement("SELECT set_config('flexcrm.company_mode', 'company', true)");

            return $fn($db);
        });
    }

    /**
     * @return array{profileId: string, envelopeId: string, partyId: string, attemptId: string, operationId: string, digest: string, revisionId: string}
     */
    private function seedAttemptFixture(string $companyId, ?string $processDueAt = null, ?string $providerExpiresAt = null, ?string $legalEntityRef = null): array
    {
        $legalEntity = $legalEntityRef ?? UuidV7::generate();
        $definitionId = UuidV7::generate();
        $versionId = UuidV7::generate();
        $instanceId = UuidV7::generate();
        $profileId = UuidV7::generate();
        $envelopeId = UuidV7::generate();
        $partyId = UuidV7::generate();
        $nodeId = UuidV7::generate();
        $revisionId = UuidV7::generate();
        $subjectId = UuidV7::generate();
        $digest = str_repeat('a1', 32);

        $this->withRoleScope('crm_core_maintenance', $companyId, $this->actor1, function (Connection $db) use (
            $companyId, $legalEntity, $definitionId, $versionId, $instanceId, $profileId, $envelopeId, $partyId, $nodeId, $revisionId, $subjectId, $digest
        ): void {
            $db->statement("SELECT set_config('flexcrm.company_mode', 'system', true)");
            $db->insert(
                "INSERT INTO workflows.definitions (company_id, id, slug, kind, is_active) VALUES (?, ?, ?, 'dag_workflow', true)",
                [$companyId, $definitionId, 'signing-' . $definitionId],
            );
            $db->insert(
                "INSERT INTO workflows.versions (company_id, id, definition_id, version_no, status, engine, graph_json, graph_hash, validation_digest) VALUES (?, ?, ?, 1, 'published', 'db_dag', '{}'::jsonb, 'h1', 'v1')",
                [$companyId, $versionId, $definitionId],
            );
            $db->insert(
                "INSERT INTO workflows.instances (company_id, id, definition_id, version_id, engine, operation_id, input_hash, status, subject_type, subject_id, initiator_id, context_json) VALUES (?, ?, ?, ?, 'db_dag', ?, 'ih1', 'running', 'contract', ?, ?, '{}'::jsonb)",
                [$companyId, $instanceId, $definitionId, $versionId, 'op-' . $instanceId, $subjectId, $this->actor1],
            );
            $db->insert(
                <<<'SQL'
                INSERT INTO workflows.signing_profiles (
                    company_id, id, legal_entity_ref, provider, provider_scope_key, profile_version, valid_from, config_ref
                ) VALUES (?, ?, ?, 'simulator', ?, 1, '2026-12-01T00:00:00Z', ?)
                SQL,
                [$companyId, $profileId, $legalEntity, 'goskey-sim-' . $profileId, UuidV7::generate()],
            );

            $db->insert(
                <<<'SQL'
                INSERT INTO workflows.signing_envelopes (
                    company_id, id, instance_id, legal_entity_ref, subject_type, subject_id,
                    node_id, revision_kind, revision_id, digest, route_version, state, operation_id
                ) VALUES (?, ?, ?, ?, 'contract', ?, ?, 'file', ?, decode(?, 'hex'), 1, 'ready', ?)
                SQL,
                [$companyId, $envelopeId, $instanceId, $legalEntity, $subjectId, $nodeId, $revisionId, $digest, UuidV7::generate()],
            );

            $db->insert(
                <<<'SQL'
                INSERT INTO workflows.signing_parties (
                    company_id, id, envelope_id, ordinal, identity_ref, authority_ref, required, state
                ) VALUES (?, ?, ?, 1, ?, 'synthetic-company-representative', true, 'ready')
                SQL,
                [$companyId, $partyId, $envelopeId, $this->actor1],
            );
        });

        $advanceRepo = new AdvanceSigningPartyRepository();
        $created = $this->withRoleScope('crm_core_runtime', $companyId, $this->actor1, fn (Connection $db) => $advanceRepo->createAttemptIntent(
            db: $db,
            companyId: $companyId,
            envelopeId: $envelopeId,
            partyId: $partyId,
            expectedVersion: 1,
            profileRef: $profileId,
            profileVersion: 1,
            idempotencyKey: 'start-' . UuidV7::generate(),
            processDueAt: $processDueAt ?? gmdate('c', time() + 86400 * 7),
            providerExpiresAt: $providerExpiresAt ?? gmdate('c', time() + 3600),
        ));

        return [
            'profileId' => $profileId,
            'envelopeId' => $envelopeId,
            'partyId' => $partyId,
            'attemptId' => $created['attemptRef'],
            'operationId' => $created['operationId'],
            'digest' => $digest,
            'revisionId' => $revisionId,
        ];
    }

    public function testCancelSigningAttemptIdempotencyVersionConflictAndConfirmedRejection(): void
    {
        $fx = $this->seedAttemptFixture($this->companyA);
        $repo = new ReconcileSigningAttemptRepository();

        // 1. Cross-tenant cancel is invisible (404 via RLS)
        try {
            $this->withRoleScope('crm_core_worker', $this->companyB, $this->actor1, fn (Connection $db) => $repo->requestCancel(
                $db, $this->companyB, $fx['attemptId'], 1, 'Cross-tenant cancel', 'cancel-key-b',
            ));
            self::fail('Expected 404 for cross-tenant cancel.');
        } catch (DomainProblem $e) {
            self::assertSame(404, $e->httpStatus());
        }

        // 2. Stale expectedVersion -> 409 version_conflict
        try {
            $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $repo->requestCancel(
                $db, $this->companyA, $fx['attemptId'], 99, 'Stale version', 'cancel-key-stale',
            ));
            self::fail('Expected 409 version_conflict.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('workflows.version_conflict', $e->errorCode);
        }

        // 3. Valid cancel -> 202 cancel_requested
        $cancelRes = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $repo->requestCancel(
            $db, $this->companyA, $fx['attemptId'], 1, 'Сценарий отмены имитатора', 'cancel-key-1',
        ));
        self::assertSame('cancel_requested', $cancelRes['state']);
        self::assertSame($fx['attemptId'], $cancelRes['attemptRef']);
        self::assertSame('/api/v1/processes/signing/attempts/' . $fx['attemptId'], $cancelRes['statusUrl']);

        // 4. Idempotent replay with same key & reason -> same operationId
        $replayRes = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $repo->requestCancel(
            $db, $this->companyA, $fx['attemptId'], 1, 'Сценарий отмены имитатора', 'cancel-key-1',
        ));
        self::assertSame($cancelRes['operationId'], $replayRes['operationId']);

        // 5. Same key with different reason -> 409 idempotency_conflict
        try {
            $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $repo->requestCancel(
                $db, $this->companyA, $fx['attemptId'], 1, 'Другой повод отмены', 'cancel-key-1',
            ));
            self::fail('Expected 409 idempotency_conflict.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('workflows.idempotency_conflict', $e->errorCode);
        }

        // 6. Attempt that already has verified evidence cannot be cancelled (409 attempt_already_confirmed)
        $fx2 = $this->seedAttemptFixture($this->companyA);
        $advanceRepo = new AdvanceSigningPartyRepository();
        $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $advanceRepo->applyVerifiedOutcome(
            $db,
            $this->companyA,
            new AdvanceSigningPartyInput(
                envelopeId: $fx2['envelopeId'],
                partyId: $fx2['partyId'],
                attemptId: $fx2['attemptId'],
                operationId: $fx2['operationId'],
                outcome: 'confirmed',
                sourceRevisionId: $fx2['revisionId'],
                sourceDigest: $fx2['digest'],
                evidenceId: UuidV7::generate(),
            ),
        ));

        try {
            $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $repo->requestCancel(
                $db, $this->companyA, $fx2['attemptId'], 2, 'Cancel after confirmed', 'cancel-key-confirmed',
            ));
            self::fail('Expected 409 attempt_already_confirmed.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('workflows.attempt_already_confirmed', $e->errorCode);
        }
    }

    public function testReconcileSigningAttemptPreservesLockedProfileAndRejectsConflicts(): void
    {
        $fx = $this->seedAttemptFixture($this->companyA, legalEntityRef: $this->legalEntityA);
        $repo = new ReconcileSigningAttemptRepository();

        // Add a newer profile v2 for the same legal entity — existing attempt MUST stay locked to v1
        $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, function (Connection $db): void {
            $db->insert(
                <<<'SQL'
                INSERT INTO workflows.signing_profiles (
                    company_id, id, legal_entity_ref, provider, provider_scope_key, profile_version, valid_from, config_ref
                ) VALUES (?, ?, ?, 'simulator', 'goskey-sim-v2', 2, '2026-12-17T00:00:00Z', ?)
                SQL,
                [$this->companyA, UuidV7::generate(), $this->legalEntityA, UuidV7::generate()],
            );
        });

        // Reconcile with mismatched locked profile version -> 409 locked_profile_revision_changed
        try {
            $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $repo->requestReconcile(
                $db, $this->companyA, $fx['attemptId'], 1, 'Check v2', 'reconcile-key-wrong-profile', 2,
            ));
            self::fail('Expected 409 locked_profile_revision_changed.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('workflows.locked_profile_revision_changed', $e->errorCode);
        }

        // Valid reconcile against locked profile v1 -> 202 reconciling
        $res = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $repo->requestReconcile(
            $db, $this->companyA, $fx['attemptId'], 1, 'Manual reconcile', 'reconcile-key-1', 1,
        ));
        self::assertSame('reconciling', $res['state']);
        self::assertSame($fx['attemptId'], $res['attemptRef']);

        // Idempotent replay -> same operationId
        $replay = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $repo->requestReconcile(
            $db, $this->companyA, $fx['attemptId'], 1, 'Manual reconcile', 'reconcile-key-1', 1,
        ));
        self::assertSame($res['operationId'], $replay['operationId']);

        // Stale expectedVersion with fresh key -> 409 version_conflict
        try {
            $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $repo->requestReconcile(
                $db, $this->companyA, $fx['attemptId'], 1, 'Stale reconcile', 'reconcile-key-2', 1,
            ));
            self::fail('Expected 409 version_conflict.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('workflows.version_conflict', $e->errorCode);
        }
    }

    public function testSimulatorReceiptSucceededDoesNotConfirmPartyBeforeFilesEvidenceAndDeduplicates(): void
    {
        $fx = $this->seedAttemptFixture($this->companyA);
        $action = new ReceiveSimulatedSigningReceiptAction(new ReconcileSigningAttemptRepository());
        $receiptRef = UuidV7::generate();
        $artifactNodeId = UuidV7::generate();
        $artifactRevId = UuidV7::generate();
        $artifactDigest = str_repeat('b2', 32);

        $payload = [
            'receiptRef' => $receiptRef,
            'attemptRef' => $fx['attemptId'],
            'status' => 'succeeded',
            'profileVersion' => 1,
            'occurredAt' => gmdate('c'),
            'sourceDigest' => $fx['digest'],
            'artifactRef' => [
                'nodeId' => $artifactNodeId,
                'revisionId' => $artifactRevId,
            ],
            'artifactDigest' => $artifactDigest,
        ];

        // 1. Positive simulator receipt -> verifying (requiresFilesEvidence = true), ZERO party confirmation!
        $recorded = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $action->handle(
            $db, $this->companyA, $payload,
        ));
        self::assertSame('verifying', $recorded['attemptState']);
        self::assertTrue($recorded['requiresFilesEvidence']);
        self::assertFalse($recorded['replayed']);

        // Verify party is still 'ready' (NOT confirmed without Files evidence)
        $partyState = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => (string) $db->selectOne(
            'SELECT state FROM workflows.signing_parties WHERE company_id = ? AND id = ?',
            [$this->companyA, $fx['partyId']],
        )->state);
        self::assertSame('ready', $partyState);

        // 2. Identical replay under same receiptRef -> replayed = true
        $replayed = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $action->handle(
            $db, $this->companyA, $payload,
        ));
        self::assertTrue($replayed['replayed']);
        self::assertSame('verifying', $replayed['attemptState']);

        // 3. Same receiptRef with different canonical input -> 409 idempotency_conflict
        $mutated = $payload;
        $mutated['artifactDigest'] = str_repeat('dd', 32);
        try {
            $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $action->handle(
                $db, $this->companyA, $mutated,
            ));
            self::fail('Expected 409 idempotency_conflict for mutated receiptRef.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('workflows.idempotency_conflict', $e->errorCode);
        }
    }

    public function testLateConfirmationMovesToUncertainAndTerminalConflictRoutesToReview(): void
    {
        $action = new ReceiveSimulatedSigningReceiptAction(new ReconcileSigningAttemptRepository());

        // 1. Late confirmation after provider window -> uncertain (not verifying/confirmed)
        $fxLate = $this->seedAttemptFixture(
            $this->companyA,
            processDueAt: gmdate('c', time() + 86400 * 7),
            providerExpiresAt: gmdate('c', time() - 600),
        );
        $lateRes = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $action->handle(
            $db,
            $this->companyA,
            [
                'receiptRef' => UuidV7::generate(),
                'attemptRef' => $fxLate['attemptId'],
                'status' => 'succeeded',
                'profileVersion' => 1,
                'occurredAt' => gmdate('c'),
                'sourceDigest' => $fxLate['digest'],
                'artifactRef' => ['nodeId' => UuidV7::generate(), 'revisionId' => UuidV7::generate()],
                'artifactDigest' => str_repeat('c3', 32),
            ],
        ));
        self::assertSame('uncertain', $lateRes['attemptState']);
        self::assertFalse($lateRes['requiresFilesEvidence']);

        // 2. Terminal conflict: cancelled attempt receives late succeeded receipt -> conflict for manual review
        $fxConflict = $this->seedAttemptFixture($this->companyA);
        $cancelReceipt = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $action->handle(
            $db,
            $this->companyA,
            [
                'receiptRef' => UuidV7::generate(),
                'attemptRef' => $fxConflict['attemptId'],
                'status' => 'cancelled',
                'profileVersion' => 1,
                'occurredAt' => gmdate('c'),
                'sourceDigest' => $fxConflict['digest'],
            ],
        ));
        self::assertSame('cancelled', $cancelReceipt['attemptState']);

        $conflictRes = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $action->handle(
            $db,
            $this->companyA,
            [
                'receiptRef' => UuidV7::generate(),
                'attemptRef' => $fxConflict['attemptId'],
                'status' => 'succeeded',
                'profileVersion' => 1,
                'occurredAt' => gmdate('c'),
                'sourceDigest' => $fxConflict['digest'],
                'artifactRef' => ['nodeId' => UuidV7::generate(), 'revisionId' => UuidV7::generate()],
                'artifactDigest' => str_repeat('e5', 32),
            ],
        ));
        self::assertSame('conflict', $conflictRes['attemptState']);
        self::assertTrue($conflictRes['conflict']);

        // 3. Refused vs Expired are distinguishable terminal outcomes
        $fxRefused = $this->seedAttemptFixture($this->companyA);
        $refusedRes = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $action->handle(
            $db,
            $this->companyA,
            [
                'receiptRef' => UuidV7::generate(),
                'attemptRef' => $fxRefused['attemptId'],
                'status' => 'refused',
                'profileVersion' => 1,
                'occurredAt' => gmdate('c'),
                'sourceDigest' => $fxRefused['digest'],
            ],
        ));
        self::assertSame('refused', $refusedRes['attemptState']);

        $fxExpired = $this->seedAttemptFixture($this->companyA);
        $expiredRes = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) => $action->handle(
            $db,
            $this->companyA,
            [
                'receiptRef' => UuidV7::generate(),
                'attemptRef' => $fxExpired['attemptId'],
                'status' => 'expired',
                'profileVersion' => 1,
                'occurredAt' => gmdate('c'),
                'sourceDigest' => $fxExpired['digest'],
            ],
        ));
        self::assertSame('expired', $expiredRes['attemptState']);
    }
}
