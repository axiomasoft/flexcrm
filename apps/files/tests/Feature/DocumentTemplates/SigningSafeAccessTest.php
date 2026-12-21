<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentTemplates;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\DownloadSigningArtifactInput;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ReadSigningArtifactInput;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ReadSigningEvidenceInput;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ReadSigningEvidenceQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\SigningSafeInput;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories\SigningEvidenceRepository;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Wire\WorkflowsSigningSafeAccessClient;
use FlexCrm\Modules\DocumentVault\Application\Stream\Services\StreamGrant;
use FlexCrm\Modules\DocumentVault\Infrastructure\Crypto\LaravelStreamGrantCodec;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuid;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Encryption\Encrypter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 5).'/modules/files/DocumentTemplates/src/Infrastructure/Wire/WorkflowsSigningSafeAccessClient.php';
require_once dirname(__DIR__, 5).'/modules/files/DocumentTemplates/src/Application/Queries/ListSigningSafeQuery.php';
require_once dirname(__DIR__, 5).'/modules/files/DocumentTemplates/src/Application/Queries/SigningSafeInput.php';
require_once dirname(__DIR__, 5).'/modules/files/DocumentTemplates/src/Application/Queries/ReadSigningArtifactQuery.php';
require_once dirname(__DIR__, 5).'/modules/files/DocumentTemplates/src/Application/Queries/ReadSigningArtifactInput.php';
require_once dirname(__DIR__, 5).'/modules/files/DocumentTemplates/src/Application/Actions/GrantSigningArtifactDownloadAction.php';
require_once dirname(__DIR__, 5).'/modules/files/DocumentTemplates/src/Application/Actions/DownloadSigningArtifactInput.php';
require_once dirname(__DIR__, 5).'/modules/files/DocumentTemplates/src/Application/Queries/ReadSigningEvidenceQuery.php';
require_once dirname(__DIR__, 5).'/modules/files/DocumentTemplates/src/Infrastructure/Repositories/SigningEvidenceRepository.php';

final class SigningSafeAccessTest extends TestCase
{
    public function test_signing_stream_grant_is_isolated_from_legacy_stream_verify(): void
    {
        $grants = new StreamGrant(new LaravelStreamGrantCodec(new Encrypter(random_bytes(32), 'aes-256-cbc')));
        $scope = new FilesScope($this->scope('00000000-0000-7000-8000-000000000020'));
        $otherCompany = new FilesScope($this->scope('00000000-0000-7000-8000-000000000099'));
        $node = '00000000-0000-7000-8000-000000000013';
        $revision = '00000000-0000-7000-8000-000000000024';
        $digest = '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3';
        $envelope = '00000000-0000-7000-8000-000000000020';
        $now = 1_800_000_000;

        $token = $grants->issueSigning($scope, $node, $revision, 'file', $digest, $envelope, 60, $now);

        $inspected = $grants->inspect($scope, $token, $now + 10);
        self::assertSame('signing', $inspected['purpose']);
        self::assertSame($node, $inspected['node']);
        self::assertSame($revision, $inspected['revision']);
        self::assertSame('file', $inspected['revisionKind']);
        self::assertSame($digest, $inspected['sourceDigest']);
        self::assertSame($envelope, $inspected['envelopeRef']);

        // Standard verify() MUST reject signing grants so recheck cannot be bypassed.
        try {
            $grants->verify($scope, $token, $now + 10);
            self::fail('Expected legacy verify() to reject signing grant.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Invalid', $error->getMessage());
        }

        // Cross-company scope and expired TTL must fail closed.
        try {
            $grants->inspect($otherCompany, $token, $now + 10);
            self::fail('Expected cross-company inspect() to fail.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Invalid', $error->getMessage());
        }
        try {
            $grants->inspect($scope, $token, $now + 61);
            self::fail('Expected expired inspect() to fail.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Invalid', $error->getMessage());
        }
    }

    public function test_safe_access_client_refuses_calls_inside_open_transaction(): void
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $conn->method('transactionLevel')->willReturn(1);
        $db = $this->createMock(DatabaseManager::class);
        $db->method('getConnections')->willReturn(['pgsql' => $conn]);
        $app = $this->createMock(Application::class);
        $client = new WorkflowsSigningSafeAccessClient($app, $db);

        try {
            $_ = $client->checkBatch($this->scope('00000000-0000-7000-8000-000000000020'), 'read', [[
                'checkRef' => 'c1',
                'sourceRef' => [
                    'nodeId' => '00000000-0000-7000-8000-000000000013',
                    'revisionKind' => 'file',
                    'revisionId' => '00000000-0000-7000-8000-000000000024',
                ],
                'sourceDigest' => '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3',
            ]]);
            self::fail('Expected open-transaction checkBatch to fail closed with 503.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
        }
    }

    public function test_safe_inputs_reject_invalid_filters_and_identifiers(): void
    {
        $validFilter = new SigningSafeInput(
            state: 'sealed',
            from: '2026-12-01T00:00:00Z',
            until: '2026-12-31T23:59:59+04:00',
            limit: 25,
        );
        self::assertSame('sealed', $validFilter->state);
        self::assertSame(25, $validFilter->limit);

        foreach ([
            fn () => new SigningSafeInput(limit: 51),
            fn () => new SigningSafeInput(state: 'unknown'),
            fn () => new SigningSafeInput(partyId: 'bad'),
            fn () => new SigningSafeInput(from: 'not-a-timestamp'),
            fn () => new SigningSafeInput(from: '2026-02-30T00:00:00Z'),
            fn () => new SigningSafeInput(until: '2026-12-01'),
            fn () => new SigningSafeInput(from: '2026-12-31T00:00:00Z', until: '2026-12-01T00:00:00Z'),
            fn () => new ReadSigningArtifactInput('bad'),
            fn () => new DownloadSigningArtifactInput('00000000-0000-7000-8000-000000000001', 'bad', '00000000-0000-7000-8000-000000000020'),
            fn () => new DownloadSigningArtifactInput('00000000-0000-7000-8000-000000000001', '00000000-0000-7000-8000-000000000024', 'bad'),
        ] as $factory) {
            try {
                $factory();
                self::fail('Expected invalid safe input to throw DomainProblem.');
            } catch (DomainProblem $problem) {
                self::assertSame(422, $problem->httpStatus());
            }
        }
    }

    public function test_direct_get_evidence_returns_404_when_files_acl_revoked_and_503_when_workflows_unavailable(): void
    {
        $companyId = '00000000-0000-7000-8000-000000000020';
        $evidenceId = '00000000-0000-7000-8000-000000000025';
        $scope = $this->scope($companyId);
        $zero = SdkUuid::fromString('00000000-0000-7000-8000-000000000000');
        $opCtx = new OperationContext(
            accountId: SdkUuid::fromString($scope->accountId),
            activeCompanyId: SdkUuid::fromString($companyId),
            companyMode: 'company',
            visibleCompanyIds: [$companyId],
            actorUserId: SdkUuid::fromString((string) $scope->actorId),
            activeRoleId: SdkUuid::fromString((string) $scope->activeRoleId),
            orgScopeLtree: null,
            licensedAppSlots: [],
            policyEpoch: 1,
            operationId: $zero,
            idempotencyKey: null,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );

        $row = (object) [
            'id' => $evidenceId,
            'company_id' => $companyId,
            'envelope_id' => '00000000-0000-7000-8000-000000000020',
            'attempt_id' => '00000000-0000-7000-8000-000000000021',
            'party_id' => '00000000-0000-7000-8000-000000000023',
            'profile_id' => '00000000-0000-7000-8000-000000000044',
            'source_node_id' => '00000000-0000-7000-8000-000000000013',
            'source_revision_kind' => 'file',
            'source_revision_id' => '00000000-0000-7000-8000-000000000024',
            'source_digest' => '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3',
            'artifact_node_id' => '00000000-0000-7000-8000-000000000045',
            'artifact_revision_id' => '00000000-0000-7000-8000-000000000046',
            'artifact_digest' => 'c5098787f6fb0e41fa07c1bef5982eaf681fb4d330be47bf936930279f542ce7',
            'received_at' => '2026-12-21T06:00:00Z',
            'verdict' => 'valid',
            'receipt_id' => '00000000-0000-7000-8000-000000000022',
        ];

        $conn = $this->createMock(Connection::class);
        $conn->method('selectOne')->willReturn($row);
        $conn->method('transactionLevel')->willReturn(0);
        $conn->method('transaction')->willReturnCallback(static fn ($fn) => $fn($conn));
        $db = $this->createMock(DatabaseManager::class);
        $db->method('connection')->willReturn($conn);
        $db->method('getConnections')->willReturn(['pgsql' => $conn]);

        $tx = null;

        $app = $this->createMock(Application::class);
        $safeAccess = new WorkflowsSigningSafeAccessClient($app, $db);

        // 1. Files ACL revoked => 404 without metadata (never exposes verdict, receiptRef, or digests).
        $revokedFilesQuery = new ReadSigningEvidenceQuery(
            $db,
            $tx,
            new SigningEvidenceRepository(),
            $safeAccess,
            $scope,
            filesAclChecker: static fn (): bool => false,
        );
        try {
            $revokedFilesQuery->handle(new ReadSigningEvidenceInput($evidenceId), $opCtx);
            self::fail('Expected 404 when Files ACL is revoked.');
        } catch (DomainProblem $problem) {
            self::assertSame(404, $problem->httpStatus());
            self::assertStringNotContainsString($row->receipt_id, $problem->getMessage());
            self::assertStringNotContainsString($row->source_digest, $problem->getMessage());
        }

        // 2. Files ACL current, Workflows verify unavailable => 503 without metadata.
        $unavailableQuery = new ReadSigningEvidenceQuery(
            $db,
            $tx,
            new SigningEvidenceRepository(),
            $safeAccess,
            $scope,
            filesAclChecker: static fn (): bool => true,
        );
        try {
            $unavailableQuery->handle(new ReadSigningEvidenceInput($evidenceId), $opCtx);
            self::fail('Expected 503 when Workflows verify is unavailable.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
            self::assertStringNotContainsString($row->receipt_id, $problem->getMessage());
            self::assertStringNotContainsString($row->source_digest, $problem->getMessage());
        }
    }

    private function scope(string $companyId): ScopeContext
    {
        return new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: '00000000-0000-7000-8000-000000000010',
            incarnation: 'active',
            scopeId: $companyId,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$companyId],
            actorId: '00000000-0000-7000-8000-000000000030',
            activeRoleId: '00000000-0000-7000-8000-000000000040',
            searchPath: SchemaSearchPath::from(['files', 'ext']),
            scopeGucNoun: 'company',
        );
    }
}
