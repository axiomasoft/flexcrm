<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Workflows;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Application\Actions\AdvanceSigningPartyAction;
use FlexCrm\Modules\Workflows\Application\Dtos\AdvanceSigningPartyInput;
use FlexCrm\Modules\Workflows\Infrastructure\Consumers\SigningEvidenceConsumer;
use FlexCrm\Modules\Workflows\Infrastructure\Queue\SigningAttemptWorker;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\AdvanceSigningPartyRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;

final class AdvanceSigningPartyTest extends TestCase
{
    private ?PDO $adminPdo = null;
    private ?PostgresConnection $db = null;
    private string $dbName = '';
    private string $companyA = '00000000-0000-7000-8000-00000000a001';
    private string $companyB = '00000000-0000-7000-8000-00000000b002';
    private string $accountId = '00000000-0000-7000-8000-000000000001';
    private string $actor1 = '00000000-0000-7000-8000-000000000101';
    private string $actor2 = '00000000-0000-7000-8000-000000000102';
    private string $legalEntityA = '00000000-0000-7000-8000-00000000e001';
    private string $legalEntityB = '00000000-0000-7000-8000-00000000e002';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $root = dirname(__DIR__, 5);
        require_once $root . '/apps/crm/app/Operations/CrmOperationIntentHandler.php';
        require_once $root . '/modules/crm/Workflows/src/Domain/Problems/WorkflowsProblems.php';
        require_once $root . '/modules/crm/Workflows/src/Application/Dtos/AdvanceSigningPartyInput.php';
        require_once $root . '/modules/crm/Workflows/src/Infrastructure/Repositories/AdvanceSigningPartyRepository.php';
        require_once $root . '/modules/crm/Workflows/src/Application/Actions/AdvanceSigningPartyAction.php';
        require_once $root . '/modules/crm/Workflows/src/Infrastructure/Consumers/SigningEvidenceConsumer.php';
        require_once $root . '/modules/crm/Workflows/src/Infrastructure/Queue/SigningAttemptWorker.php';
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
        $this->dbName = 'flexcrm_test_f92_' . strtolower($runId) . '_' . bin2hex(random_bytes(3));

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
            $ref->setAccessible(true);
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

            return $fn($db);
        });
    }

    /**
     * @return array{instanceId: string, profileId: string, envelopeId: string, party1Id: string, party2Id: string, revisionId: string, digest: string}
     */
    private function seedEnvelopeFixture(string $companyId, string $legalEntityRef): array
    {
        $instanceId = UuidV7::generate();
        $definitionId = UuidV7::generate();
        $versionId = UuidV7::generate();
        $profileId = UuidV7::generate();
        $envelopeId = UuidV7::generate();
        $party1Id = UuidV7::generate();
        $party2Id = UuidV7::generate();
        $revisionId = UuidV7::generate();
        $nodeId = UuidV7::generate();
        $subjectId = UuidV7::generate();
        $digest = str_repeat('ab', 32);

        $this->withRoleScope('crm_core_maintenance', $companyId, $this->actor1, function (Connection $db) use (
            $companyId, $definitionId, $versionId, $instanceId, $profileId, $legalEntityRef,
            $envelopeId, $party1Id, $party2Id, $revisionId, $nodeId, $subjectId, $digest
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
                    company_id, id, legal_entity_ref, provider, provider_scope_key, profile_version, config_ref, valid_from
                ) VALUES (?, ?, ?, 'simulator', ?, 1, ?, now() - interval '1 hour')
                SQL,
                [$companyId, $profileId, $legalEntityRef, 'sim:' . $legalEntityRef, UuidV7::generate()],
            );
            $db->insert(
                <<<'SQL'
                INSERT INTO workflows.signing_envelopes (
                    company_id, id, instance_id, route_version, legal_entity_ref, subject_type, subject_id,
                    node_id, revision_kind, revision_id, digest, state, operation_id
                ) VALUES (?, ?, ?, 1, ?, 'contract', ?, ?, 'file', ?, decode(?, 'hex'), 'ready', ?)
                SQL,
                [$companyId, $envelopeId, $instanceId, $legalEntityRef, $subjectId, $nodeId, $revisionId, $digest, UuidV7::generate()],
            );
            $db->insert(
                "INSERT INTO workflows.signing_parties (company_id, id, envelope_id, ordinal, identity_ref, authority_ref, required, state) VALUES (?, ?, ?, 1, ?, 'company-rep', true, 'ready')",
                [$companyId, $party1Id, $envelopeId, $this->actor1],
            );
            $db->insert(
                "INSERT INTO workflows.signing_parties (company_id, id, envelope_id, ordinal, identity_ref, authority_ref, required, state) VALUES (?, ?, ?, 2, ?, 'counterparty', true, 'waiting')",
                [$companyId, $party2Id, $envelopeId, $this->actor2],
            );
        });

        return [
            'instanceId' => $instanceId,
            'profileId' => $profileId,
            'envelopeId' => $envelopeId,
            'party1Id' => $party1Id,
            'party2Id' => $party2Id,
            'revisionId' => $revisionId,
            'digest' => $digest,
        ];
    }

    public function test_sequential_party_queue_advances_only_after_verified_files_evidence_and_completes_envelope(): void
    {
        $fx = $this->seedEnvelopeFixture($this->companyA, $this->legalEntityA);
        $repo = new AdvanceSigningPartyRepository();
        $worker = new SigningAttemptWorker($repo, new AdvanceSigningPartyAction($repo));

        // 1. Party 2 cannot start before Party 1 is confirmed
        try {
            $this->withRoleScope('crm_core_runtime', $this->companyA, $this->actor2, fn (Connection $db) =>
                $repo->createAttemptIntent(
                    $db, $this->companyA, $fx['envelopeId'], $fx['party2Id'], 1, $fx['profileId'], 1,
                    'idem-p2-early', gmdate('c', time() + 3600), gmdate('c', time() + 1800),
                ),
            );
            self::fail('Expected out-of-order party 2 attempt to fail with 409.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
        }

        // 2. Party 1 starts attempt under crm_core_runtime (persists intent before I/O)
        $attempt1 = $this->withRoleScope('crm_core_runtime', $this->companyA, $this->actor1, fn (Connection $db) =>
            $repo->createAttemptIntent(
                $db, $this->companyA, $fx['envelopeId'], $fx['party1Id'], 1, $fx['profileId'], 1,
                'idem-p1-start', gmdate('c', time() + 3600), gmdate('c', time() + 1800),
            ),
        );
        self::assertSame('queued', $attempt1['state']);
        self::assertSame('simulator', $attempt1['environment']);

        // Idempotent replay returns same attemptRef
        $replay1 = $this->withRoleScope('crm_core_runtime', $this->companyA, $this->actor1, fn (Connection $db) =>
            $repo->createAttemptIntent(
                $db, $this->companyA, $fx['envelopeId'], $fx['party1Id'], 1, $fx['profileId'], 1,
                'idem-p1-start', gmdate('c', time() + 3600), gmdate('c', time() + 1800),
            ),
        );
        self::assertSame($attempt1['attemptRef'], $replay1['attemptRef']);

        // Worker marks attempt dispatched -> verifying
        $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) =>
            $worker->recordDispatch($db, $this->companyA, $attempt1['attemptRef'], 'sim-op-1', 'verifying'),
        );

        // 3. Deliver Files evidence event for Party 1 via SigningEvidenceConsumer (live transition enabled)
        $consumer = new SigningEvidenceConsumer(liveTransitionEnabled: true);
        $consumer->registerAttemptFixture([
            'companyId' => $this->companyA,
            'envelopeRef' => $fx['envelopeId'],
            'attemptRef' => $attempt1['attemptRef'],
            'partyRef' => $fx['party1Id'],
            'profileVersion' => 1,
            'sourceDigest' => $fx['digest'],
        ]);

        $evidence1 = UuidV7::generate();
        $receipt1 = UuidV7::generate();
        $event1 = [
            'envelopeRef' => $fx['envelopeId'],
            'evidenceRef' => $evidence1,
            'attemptRef' => $attempt1['attemptRef'],
            'receiptRef' => $receipt1,
            'partyRef' => $fx['party1Id'],
            'sourceDigest' => $fx['digest'],
            'artifactDigest' => str_repeat('cd', 32),
            'verdict' => 'valid',
        ];

        $res1 = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) =>
            $consumer->consumeAndAdvance($db, $this->companyA, $event1, $attempt1['operationId'], $fx['revisionId']),
        );
        self::assertSame('recorded', $res1['status']);
        self::assertTrue($res1['partyTransitionTriggered']);
        self::assertTrue($res1['transition']['applied']);
        self::assertSame('confirmed', $res1['transition']['partyState']);
        self::assertSame('pending', $res1['transition']['envelopeState']);
        self::assertSame($fx['party2Id'], $res1['transition']['nextPartyId']);

        // 4. Replay of the exact same evidence event leaves single transition (idempotent)
        $dup1 = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) =>
            $consumer->consumeAndAdvance($db, $this->companyA, $event1, $attempt1['operationId'], $fx['revisionId']),
        );
        self::assertSame('duplicate', $dup1['status']);
        self::assertFalse($dup1['partyTransitionTriggered']);

        // 5. Party 2 can now start attempt (envelope version is now 2)
        $attempt2 = $this->withRoleScope('crm_core_runtime', $this->companyA, $this->actor2, fn (Connection $db) =>
            $repo->createAttemptIntent(
                $db, $this->companyA, $fx['envelopeId'], $fx['party2Id'], 2, $fx['profileId'], 1,
                'idem-p2-start', gmdate('c', time() + 3600), gmdate('c', time() + 1800),
            ),
        );
        $evidence2 = UuidV7::generate();
        $res2 = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor2, fn (Connection $db) =>
            $worker->applyEvidenceOutcome($db, $this->companyA, new AdvanceSigningPartyInput(
                envelopeId: $fx['envelopeId'],
                partyId: $fx['party2Id'],
                attemptId: $attempt2['attemptRef'],
                operationId: $attempt2['operationId'],
                sourceRevisionId: $fx['revisionId'],
                sourceDigest: $fx['digest'],
                outcome: 'confirmed',
                evidenceId: $evidence2,
            )),
        );
        self::assertTrue($res2['applied']);
        self::assertSame('complete', $res2['envelopeState']);
        self::assertNull($res2['nextPartyId']);
    }

    public function test_rejects_mismatched_legal_entity_profile_stale_revision_and_manual_confirm_without_evidence(): void
    {
        $fx = $this->seedEnvelopeFixture($this->companyA, $this->legalEntityA);
        $repo = new AdvanceSigningPartyRepository();

        // Insert a profile for a DIFFERENT legal entity
        $otherProfileId = UuidV7::generate();
        $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, function (Connection $db) use ($otherProfileId): void {
            $db->insert(
                <<<'SQL'
                INSERT INTO workflows.signing_profiles (
                    company_id, id, legal_entity_ref, provider, provider_scope_key, profile_version, config_ref, valid_from
                ) VALUES (?, ?, ?, 'simulator', ?, 1, ?, now() - interval '1 hour')
                SQL,
                [$this->companyA, $otherProfileId, $this->legalEntityB, 'sim:' . $this->legalEntityB, UuidV7::generate()],
            );
        });

        try {
            $this->withRoleScope('crm_core_runtime', $this->companyA, $this->actor1, fn (Connection $db) =>
                $repo->createAttemptIntent(
                    $db, $this->companyA, $fx['envelopeId'], $fx['party1Id'], 1, $otherProfileId, 1,
                    'idem-wrong-le', gmdate('c', time() + 3600), gmdate('c', time() + 1800),
                ),
            );
            self::fail('Expected legal_entity_ref mismatch to fail with 409.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
        }

        // Manual confirm without evidenceId is rejected
        try {
            new AdvanceSigningPartyInput(
                envelopeId: $fx['envelopeId'],
                partyId: $fx['party1Id'],
                attemptId: UuidV7::generate(),
                operationId: UuidV7::generate(),
                sourceRevisionId: $fx['revisionId'],
                sourceDigest: $fx['digest'],
                outcome: 'confirmed',
                evidenceId: null,
            );
            self::fail('Expected confirmed without evidenceId to fail with 422.');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
        }

        // Stale revisionId is rejected with 409
        $attempt1 = $this->withRoleScope('crm_core_runtime', $this->companyA, $this->actor1, fn (Connection $db) =>
            $repo->createAttemptIntent(
                $db, $this->companyA, $fx['envelopeId'], $fx['party1Id'], 1, $fx['profileId'], 1,
                'idem-stale-rev', gmdate('c', time() + 3600), gmdate('c', time() + 1800),
            ),
        );

        try {
            $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) =>
                $repo->applyVerifiedOutcome($db, $this->companyA, new AdvanceSigningPartyInput(
                    envelopeId: $fx['envelopeId'],
                    partyId: $fx['party1Id'],
                    attemptId: $attempt1['attemptRef'],
                    operationId: $attempt1['operationId'],
                    sourceRevisionId: UuidV7::generate(), // wrong revision
                    sourceDigest: $fx['digest'],
                    outcome: 'confirmed',
                    evidenceId: UuidV7::generate(),
                )),
            );
            self::fail('Expected stale revision to fail with 409.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
        }
    }

    public function test_refused_and_expired_outcomes_are_distinct_and_rls_isolates_tenants(): void
    {
        $fxRefused = $this->seedEnvelopeFixture($this->companyA, $this->legalEntityA);
        $fxExpired = $this->seedEnvelopeFixture($this->companyA, $this->legalEntityB);
        $repo = new AdvanceSigningPartyRepository();

        // Refused flow
        $attRef = $this->withRoleScope('crm_core_runtime', $this->companyA, $this->actor1, fn (Connection $db) =>
            $repo->createAttemptIntent(
                $db, $this->companyA, $fxRefused['envelopeId'], $fxRefused['party1Id'], 1, $fxRefused['profileId'], 1,
                'idem-refuse', gmdate('c', time() + 3600), gmdate('c', time() + 1800),
            ),
        );
        $refRes = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) =>
            $repo->applyVerifiedOutcome($db, $this->companyA, new AdvanceSigningPartyInput(
                envelopeId: $fxRefused['envelopeId'],
                partyId: $fxRefused['party1Id'],
                attemptId: $attRef['attemptRef'],
                operationId: $attRef['operationId'],
                sourceRevisionId: $fxRefused['revisionId'],
                sourceDigest: $fxRefused['digest'],
                outcome: 'refused',
                reason: 'Counterparty declined terms',
            )),
        );
        self::assertSame('refused', $refRes['envelopeState']);

        $envView = $this->withRoleScope('crm_core_runtime', $this->companyA, $this->actor1, fn (Connection $db) =>
            $repo->readEnvelope($db, $this->companyA, $fxRefused['envelopeId'], $this->actor1, true),
        );
        self::assertNotNull($envView);
        self::assertContains('recreate_version', $envView['allowedActions']);

        // Expired flow
        $attExp = $this->withRoleScope('crm_core_runtime', $this->companyA, $this->actor1, fn (Connection $db) =>
            $repo->createAttemptIntent(
                $db, $this->companyA, $fxExpired['envelopeId'], $fxExpired['party1Id'], 1, $fxExpired['profileId'], 1,
                'idem-expire', gmdate('c', time() + 3600), gmdate('c', time() + 1800),
            ),
        );
        $expRes = $this->withRoleScope('crm_core_worker', $this->companyA, $this->actor1, fn (Connection $db) =>
            $repo->applyVerifiedOutcome($db, $this->companyA, new AdvanceSigningPartyInput(
                envelopeId: $fxExpired['envelopeId'],
                partyId: $fxExpired['party1Id'],
                attemptId: $attExp['attemptRef'],
                operationId: $attExp['operationId'],
                sourceRevisionId: $fxExpired['revisionId'],
                sourceDigest: $fxExpired['digest'],
                outcome: 'expired',
            )),
        );
        self::assertSame('expired', $expRes['envelopeState']);
        self::assertNotSame($refRes['envelopeState'], $expRes['envelopeState']);

        // Cross-tenant RLS isolation: Company B cannot see Company A's envelope or attempt
        $crossEnv = $this->withRoleScope('crm_core_runtime', $this->companyB, $this->actor1, fn (Connection $db) =>
            $repo->readEnvelope($db, $this->companyA, $fxRefused['envelopeId'], $this->actor1, true),
        );
        self::assertNull($crossEnv);

        $crossAttempt = $this->withRoleScope('crm_core_runtime', $this->companyB, $this->actor1, fn (Connection $db) =>
            $repo->readAttempt($db, $this->companyA, $attRef['attemptRef'], $this->actor1, true),
        );
        self::assertNull($crossAttempt);
    }
}
