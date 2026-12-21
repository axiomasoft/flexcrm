<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentTemplates;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\DownloadSigningArtifactInput;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ReadSigningArtifactInput;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\SigningSafeInput;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Wire\WorkflowsSigningSafeAccessClient;
use FlexCrm\Modules\DocumentVault\Application\Stream\Services\StreamGrant;
use FlexCrm\Modules\DocumentVault\Infrastructure\Crypto\LaravelStreamGrantCodec;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Encryption\Encrypter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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
