<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentTemplates;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\RecordSigningEvidenceAction;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\RecordSigningEvidenceInput;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories\SigningEvidenceRepository;
use FlexCrm\Modules\DocumentTemplates\Presentation\Wire\ReadSigningEvidenceWireHandler;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/modules/files/DocumentTemplates/src/Application/Dtos/RecordSigningEvidenceInput.php';
require_once dirname(__DIR__, 5).'/modules/files/DocumentTemplates/src/Infrastructure/Repositories/SigningEvidenceRepository.php';
require_once dirname(__DIR__, 5).'/modules/files/DocumentTemplates/src/Application/Actions/RecordSigningEvidenceAction.php';
require_once dirname(__DIR__, 5).'/modules/files/DocumentTemplates/src/Presentation/Wire/ReadSigningEvidenceWireHandler.php';

final class RecordSigningEvidenceTest extends TestCase
{
    private string $dbName = '';
    private ?PDO $adminPdo = null;
    private ?PostgresConnection $workerDb = null;
    private ?PostgresConnection $runtimeDb = null;

    protected function setUp(): void
    {
        parent::setUp();

        $host = getenv('TEST_PGHOST') ?: 'flexcrm-crmfunc-pg19';
        $port = getenv('TEST_PGPORT') ?: '5432';
        $adminUser = getenv('TEST_PGUSER') ?: 'postgres';
        $adminPass = getenv('TEST_PGPASSWORD') ?: 'postgres';
        $runId = getenv('FLEXCRM_TEST_RUN_ID') ?: bin2hex(random_bytes(4));

        $this->dbName = 'flexcrm_test_f95_'.$runId.'_'.bin2hex(random_bytes(3));
        $this->adminPdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=postgres', $host, $port),
            $adminUser,
            $adminPass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->adminPdo->exec(sprintf('CREATE DATABASE "%s" TEMPLATE template_flexcrm_v1', $this->dbName));

        $dbAdminPdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $this->dbName),
            $adminUser,
            $adminPass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $dbAdminPdo->exec(sprintf('GRANT CONNECT ON DATABASE "%s" TO office_files_worker, office_files_runtime', $this->dbName));

        // Apply F9.5 expand migration directly onto the isolated test database.
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_12_18_001091_expand_signing_evidence.php';
        $adminConn = new PostgresConnection($dbAdminPdo, $this->dbName);
        $adminConn->transaction(static function (Connection $conn) use ($migration): void {
            \Closure::bind(
                function (Connection $c): void {
                    $this->upTenant($c, new \FlexChassis\Kernel\Database\RlsPolicyBuilder($c, 'files'));
                },
                $migration,
                $migration,
            )($conn);
        });
        unset($adminConn);

        // Ensure roles exist with known passwords in test container or connect via admin SET ROLE.
        $workerPdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $this->dbName),
            $adminUser,
            $adminPass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->workerDb = new PostgresConnection($workerPdo, $this->dbName);

        $runtimePdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $this->dbName),
            $adminUser,
            $adminPass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->runtimeDb = new PostgresConnection($runtimePdo, $this->dbName);
    }

    protected function tearDown(): void
    {
        $this->workerDb = null;
        $this->runtimeDb = null;
        if ($this->adminPdo !== null && $this->dbName !== '') {
            $this->adminPdo->exec(sprintf(
                "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '%s' AND pid <> pg_backend_pid()",
                $this->dbName,
            ));
            $this->adminPdo->exec(sprintf('DROP DATABASE IF EXISTS "%s"', $this->dbName));
        }
        $this->adminPdo = null;
        parent::tearDown();
    }

    public function test_worker_records_verified_evidence_atomically_with_outbox_and_replays_idempotently(): void
    {
        assert($this->workerDb !== null);

        $companyId = UuidV7::generate();
        $scope = $this->scope($companyId);
        $input = $this->sampleInput();

        $outboxEvents = [];
        $action = new RecordSigningEvidenceAction(
            new SigningEvidenceRepository(),
            byteVerifier: static fn (array $ref, string $digest): string => 'ok',
            outboxWriter: static function (Connection $db, ScopeContext $s, string $type, array $payload) use (&$outboxEvents): void {
                $outboxEvents[] = ['type' => $type, 'payload' => $payload];
            },
        );

        // Verify bytes outside any DB transaction (S04).
        $verification = $action->verifyBytesOutsideTransaction($this->workerDb, $input);
        self::assertTrue($verification['ok']);

        // Record inside worker transaction with RLS GUCs.
        $first = $this->runAsRole($this->workerDb, 'office_files_worker', $companyId, fn (Connection $db): array =>
            $action->recordInTransaction($db, $scope, $input, $verification));

        self::assertSame('verified', $first['state']);
        self::assertArrayHasKey('evidenceRef', $first);
        self::assertCount(1, $outboxEvents);
        self::assertSame(RecordSigningEvidenceAction::EVENT_TYPE, $outboxEvents[0]['type']);
        self::assertSame($first['evidenceRef'], $outboxEvents[0]['payload']['evidenceRef']);
        self::assertArrayNotHasKey('fileBytes', $outboxEvents[0]['payload']);
        self::assertArrayNotHasKey('email', $outboxEvents[0]['payload']);

        // Idempotent replay with same operationId and same digest returns same evidenceRef and writes no duplicate.
        $replay = $this->runAsRole($this->workerDb, 'office_files_worker', $companyId, fn (Connection $db): array =>
            $action->recordInTransaction($db, $scope, $input, $verification));
        self::assertSame($first['evidenceRef'], $replay['evidenceRef']);
        self::assertSame('verified', $replay['state']);
        self::assertCount(1, $outboxEvents);

        // Different digest under the same operationId must fail with 409 Conflict.
        $conflicting = new RecordSigningEvidenceInput(
            operationId: $input->operationId,
            envelopeRef: $input->envelopeRef,
            attemptRef: $input->attemptRef,
            receiptRef: $input->receiptRef,
            partyRef: $input->partyRef,
            profileRef: $input->profileRef,
            profileVersion: $input->profileVersion,
            sourceRef: $input->sourceRef,
            sourceDigest: str_repeat('a', 64),
            artifactRef: $input->artifactRef,
            artifactDigest: $input->artifactDigest,
        );
        try {
            $this->runAsRole($this->workerDb, 'office_files_worker', $companyId, fn (Connection $db): array =>
                $action->recordInTransaction($db, $scope, $conflicting, $verification));
            self::fail('Expected 409 conflict for different digest under same operationId.');
        } catch (WireError $error) {
            self::assertSame(409, $error->status);
        }

        // Different operationId with same attemptRef+receiptRef and different digest must also fail with 409.
        $conflictingAttempt = new RecordSigningEvidenceInput(
            operationId: UuidV7::generate(),
            envelopeRef: $input->envelopeRef,
            attemptRef: $input->attemptRef,
            receiptRef: $input->receiptRef,
            partyRef: $input->partyRef,
            profileRef: $input->profileRef,
            profileVersion: $input->profileVersion,
            sourceRef: $input->sourceRef,
            sourceDigest: str_repeat('b', 64),
            artifactRef: $input->artifactRef,
            artifactDigest: $input->artifactDigest,
        );
        try {
            $this->runAsRole($this->workerDb, 'office_files_worker', $companyId, fn (Connection $db): array =>
                $action->recordInTransaction($db, $scope, $conflictingAttempt, $verification));
            self::fail('Expected 409 conflict for different digest under same attempt+receipt.');
        } catch (WireError $error) {
            self::assertSame(409, $error->status);
        }
    }

    public function test_missing_or_mismatched_artifact_returns_invalid_without_writing_evidence_row(): void
    {
        assert($this->workerDb !== null);

        $companyId = UuidV7::generate();
        $scope = $this->scope($companyId);
        $repo = new SigningEvidenceRepository();

        // Missing artifactRef => invalid with reasonCode=artifact_unavailable and 0 rows written.
        $noArtifact = new RecordSigningEvidenceInput(
            operationId: UuidV7::generate(),
            envelopeRef: UuidV7::generate(),
            attemptRef: UuidV7::generate(),
            receiptRef: UuidV7::generate(),
            partyRef: UuidV7::generate(),
            profileRef: UuidV7::generate(),
            profileVersion: 1,
            sourceRef: ['nodeId' => UuidV7::generate(), 'revisionKind' => 'file', 'revisionId' => UuidV7::generate()],
            sourceDigest: hash('sha256', 'source-bytes'),
            artifactRef: null,
            artifactDigest: null,
        );
        $action = new RecordSigningEvidenceAction($repo, static fn (): string => 'ok');
        $v1 = $action->verifyBytesOutsideTransaction($this->workerDb, $noArtifact);
        self::assertFalse($v1['ok']);
        self::assertSame('artifact_unavailable', $v1['reasonCode']);

        $res1 = $this->runAsRole($this->workerDb, 'office_files_worker', $companyId, fn (Connection $db): array =>
            $action->recordInTransaction($db, $scope, $noArtifact, $v1));
        self::assertSame('invalid', $res1['state']);
        self::assertSame('artifact_unavailable', $res1['reasonCode']);
        self::assertArrayNotHasKey('evidenceRef', $res1);

        // Artifact bytes mismatch => invalid with reasonCode=artifact_digest_mismatch.
        $mismatchAction = new RecordSigningEvidenceAction($repo, static fn (array $ref): string =>
            isset($ref['revisionKind']) ? 'ok' : 'mismatch');
        $input = $this->sampleInput();
        $v2 = $mismatchAction->verifyBytesOutsideTransaction($this->workerDb, $input);
        self::assertFalse($v2['ok']);
        self::assertSame('artifact_digest_mismatch', $v2['reasonCode']);

        // Transiently unavailable bytes => 503 with Retry-After.
        $transientAction = new RecordSigningEvidenceAction($repo, static fn (): string => 'transient_unavailable');
        try {
            $transientAction->verifyBytesOutsideTransaction($this->workerDb, $input);
            self::fail('Expected 503 on transiently unavailable bytes.');
        } catch (WireError $error) {
            self::assertSame(503, $error->status);
        }

        // Verify 0 rows were written to files.signing_evidence.
        $count = $this->runAsRole($this->workerDb, 'office_files_worker', $companyId, fn (Connection $db): int =>
            (int) $db->table('files.signing_evidence')->count());
        self::assertSame(0, $count);
    }

    public function test_runtime_role_cannot_insert_evidence_and_rls_isolates_tenants(): void
    {
        assert($this->workerDb !== null && $this->runtimeDb !== null);

        $companyA = UuidV7::generate();
        $companyB = UuidV7::generate();
        $input = $this->sampleInput();
        $repo = new SigningEvidenceRepository();
        $action = new RecordSigningEvidenceAction($repo, static fn (): string => 'ok');

        $recorded = $this->runAsRole($this->workerDb, 'office_files_worker', $companyA, fn (Connection $db): array =>
            $action->recordInTransaction($db, $this->scope($companyA), $input, ['ok' => true, 'reasonCode' => null]));
        $evidenceId = $recorded['evidenceRef'];

        // Runtime role can SELECT its own tenant's evidence.
        $foundA = $this->runAsRole($this->runtimeDb, 'office_files_runtime', $companyA, fn (Connection $db): ?array =>
            $repo->findById($db, $companyA, $evidenceId));
        self::assertNotNull($foundA);
        self::assertSame($evidenceId, $foundA['id']);

        // Runtime role cannot see Company A's evidence under Company B's RLS context.
        $foundB = $this->runAsRole($this->runtimeDb, 'office_files_runtime', $companyB, fn (Connection $db): ?array =>
            $repo->findById($db, $companyA, $evidenceId));
        self::assertNull($foundB);

        // Runtime role MUST be denied INSERT into files.signing_evidence.
        try {
            $this->runAsRole($this->runtimeDb, 'office_files_runtime', $companyA, fn (Connection $db): string =>
                $repo->insert($db, [
                    'company_id' => $companyA,
                    'envelope_id' => UuidV7::generate(),
                    'attempt_id' => UuidV7::generate(),
                    'party_id' => UuidV7::generate(),
                    'profile_id' => UuidV7::generate(),
                    'source_node_id' => UuidV7::generate(),
                    'source_revision_kind' => 'file',
                    'source_revision_id' => UuidV7::generate(),
                    'source_digest' => str_repeat('1', 64),
                    'artifact_node_id' => UuidV7::generate(),
                    'artifact_revision_id' => UuidV7::generate(),
                    'artifact_digest' => str_repeat('2', 64),
                    'received_at' => gmdate('Y-m-d\TH:i:s.v\Z'),
                    'verdict' => 'valid',
                    'verification_policy' => 'signing.evidence.v1',
                    'receipt_id' => UuidV7::generate(),
                    'operation_id' => UuidV7::generate(),
                    'input_digest' => str_repeat('3', 64),
                ]));
            self::fail('Expected office_files_runtime INSERT to be denied by PostgreSQL privileges.');
        } catch (PDOException $error) {
            self::assertSame('42501', $error->getCode());
        }
    }

    public function test_status_wire_handler_reconciles_by_operation_id_and_hides_wrong_envelope(): void
    {
        assert($this->workerDb !== null && $this->runtimeDb !== null);

        $companyId = UuidV7::generate();
        $scope = $this->scope($companyId);
        $input = $this->sampleInput();
        $repo = new SigningEvidenceRepository();
        $action = new RecordSigningEvidenceAction($repo, static fn (): string => 'ok');

        $recorded = $this->runAsRole($this->workerDb, 'office_files_worker', $companyId, fn (Connection $db): array =>
            $action->recordInTransaction($db, $scope, $input, ['ok' => true, 'reasonCode' => null]));

        $statusHandler = new ReadSigningEvidenceWireHandler($repo);

        // Matching operationId + envelopeRef + attemptRef + receiptRef => 200 verified.
        $okCall = $this->statusCall($companyId, [
            'operationId' => $input->operationId,
            'envelopeRef' => $input->envelopeRef,
            'attemptRef' => $input->attemptRef,
            'receiptRef' => $input->receiptRef,
        ]);
        $okResult = $this->runAsRole($this->workerDb, 'office_files_worker', $companyId, fn (Connection $db) =>
            $statusHandler->execute($okCall, $db, $scope));
        self::assertSame(200, $okResult->status);
        self::assertSame('verified', $okResult->data->state);
        self::assertSame($recorded['evidenceRef'], $okResult->data->evidenceRef);

        // Wrong envelopeRef => 404.
        $wrongEnvCall = $this->statusCall($companyId, [
            'operationId' => $input->operationId,
            'envelopeRef' => UuidV7::generate(),
            'attemptRef' => $input->attemptRef,
            'receiptRef' => $input->receiptRef,
        ]);
        try {
            $this->runAsRole($this->workerDb, 'office_files_worker', $companyId, fn (Connection $db) =>
                $statusHandler->execute($wrongEnvCall, $db, $scope));
            self::fail('Expected 404 for wrong envelopeRef.');
        } catch (WireError $error) {
            self::assertSame(404, $error->status);
        }

        // Wrong receiptRef => 409 conflict.
        $wrongReceiptCall = $this->statusCall($companyId, [
            'operationId' => $input->operationId,
            'envelopeRef' => $input->envelopeRef,
            'attemptRef' => $input->attemptRef,
            'receiptRef' => UuidV7::generate(),
        ]);
        try {
            $this->runAsRole($this->workerDb, 'office_files_worker', $companyId, fn (Connection $db) =>
                $statusHandler->execute($wrongReceiptCall, $db, $scope));
            self::fail('Expected 409 for mismatched receiptRef.');
        } catch (WireError $error) {
            self::assertSame(409, $error->status);
        }
    }

    /**
     * @template T
     * @param callable(Connection): T $fn
     * @return T
     */
    private function runAsRole(PostgresConnection $db, string $role, string $companyId, callable $fn): mixed
    {
        return $db->transaction(static function (Connection $conn) use ($role, $companyId, $fn): mixed {
            $conn->unprepared(sprintf('SET LOCAL ROLE %s', $role));
            $conn->selectOne("SELECT set_config('flexcrm.active_company_id', ?, true)", [$companyId]);
            $conn->selectOne("SELECT set_config('vaulter.tenant_id', ?, true)", [$companyId]);

            return $fn($conn);
        });
    }

    private function sampleInput(): RecordSigningEvidenceInput
    {
        return new RecordSigningEvidenceInput(
            operationId: UuidV7::generate(),
            envelopeRef: UuidV7::generate(),
            attemptRef: UuidV7::generate(),
            receiptRef: UuidV7::generate(),
            partyRef: UuidV7::generate(),
            profileRef: UuidV7::generate(),
            profileVersion: 3,
            sourceRef: [
                'nodeId' => UuidV7::generate(),
                'revisionKind' => 'file',
                'revisionId' => UuidV7::generate(),
            ],
            sourceDigest: '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3',
            artifactRef: [
                'nodeId' => UuidV7::generate(),
                'revisionId' => UuidV7::generate(),
            ],
            artifactDigest: 'c5098787f6fb0e41fa07c1bef5982eaf681fb4d330be47bf936930279f542ce7',
        );
    }

    private function scope(string $companyId): ScopeContext
    {
        return new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: '00000000-0000-7000-8000-000000000001',
            incarnation: '00000000-0000-7000-8000-000000000002',
            scopeId: $companyId,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$companyId],
            actorId: '00000000-0000-7000-8000-000000000003',
            activeRoleId: '00000000-0000-7000-8000-000000000004',
            searchPath: SchemaSearchPath::from(['files', 'ext']),
            activeRoleSlug: 'admin',
            scopeGucNoun: 'company',
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function statusCall(string $companyId, array $payload): WireCall
    {
        $op = new WireOperation(ReadSigningEvidenceWireHandler::OPERATION, 'POST', ReadSigningEvidenceWireHandler::PATH, mutation: false);
        $ctx = WireContext::fromClaims([
            'issuer_cell' => 'crm',
            'audience_cell' => 'files',
            'account_id' => '00000000-0000-7000-8000-000000000001',
            'incarnation' => '00000000-0000-7000-8000-000000000002',
            'company_id' => $companyId,
            'company_mode' => ScopeMode::Scoped->value,
            'actor_id' => '00000000-0000-7000-8000-000000000003',
            'active_role_id' => '00000000-0000-7000-8000-000000000004',
            'active_role_slug' => 'admin',
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'hop_count' => 0,
            'nonce' => bin2hex(random_bytes(16)),
            'issued_at_unix_ms' => (int) (microtime(true) * 1000),
        ], new \FlexChassis\Wire\Signing\WireHeaderConfig('X-Flex', 'files', ['central', 'crm', 'files'], 'central', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode'));

        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $hash = \FlexChassis\Wire\Jcs\JcsDigest::ofCanonical($json);
        $deadline = \FlexChassis\Wire\Client\WireDeadlineBudget::start(5000);

        return new WireCall(
            operation: $op,
            operationId: $payload['operationId'],
            idempotencyKey: null,
            context: $ctx,
            inputHash: $hash,
            admittedBudgetMs: 5000,
            deadline: $deadline,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            signatureHmacSha256: str_repeat('0', 64),
            canonicalPayload: $json,
        );
    }
}
