<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\Testing\ContractDouble;
use FlexChassis\Wire\Testing\DoubleServer;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Media\MessengerWireClient;
use FlexCrm\Modules\Messenger\Infrastructure\Media\S3VoiceReader;
use FlexCrm\Modules\Messenger\Infrastructure\Media\WireVaulterMediaAuthority;
use FlexCrm\Modules\Messenger\Tests\Support\AccessFixture as Fixture;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/Support/AccessFixture.php';

final class WireVaulterMediaAuthorityTest extends TestCase
{
    private const string POINTER = 'vaulter:'.Fixture::ATTACHMENT.':'.Fixture::MESSAGE.':'.'0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    #[DataProvider('scanResults')]
    public function testTheScanResultIsBoundToTheUploadOperation(string $status, ?string $definitions): void
    {
        $operation = new WireOperation('files.blobs.bind_pointer', 'POST', '/internal/v1/files/blobs/bind-pointer');
        $authority = $this->authority($operation, static function (WireCall $call) use ($status, $definitions): WireResult {
            self::assertSame(Fixture::ATTACHMENT, $call->operationId);
            self::assertSame(Fixture::ATTACHMENT, $call->idempotencyKey);
            self::assertSame(Fixture::ACTOR, $call->context->actorId);
            self::assertSame(Fixture::ROLE, $call->context->activeRoleId);
            $payload = $call->payload();
            self::assertSame(self::POINTER, $payload->pointer);
            self::assertSame($status, $payload->scan_status);
            self::assertSame($definitions, $payload->scan_definitions);

            return WireResult::applied($payload);
        });

        if ($definitions === null) {
            $authority->quarantine(self::access(), Fixture::ATTACHMENT, self::POINTER);
        } else {
            $authority->acceptClean(self::access(), Fixture::ATTACHMENT, self::POINTER, $definitions);
        }
    }

    public static function scanResults(): iterable
    {
        yield 'clean' => ['clean', '1.5.5/123'];
        yield 'quarantined' => ['quarantined', null];
    }

    #[DataProvider('downloadDecisions')]
    public function testDownloadRequiresAccessToTheExactCleanPointer(array $allowed, ?string $pointer, ?string $status, bool $grant): void
    {
        $operation = new WireOperation('files.acl.evaluate_batch', 'POST', '/internal/v1/files/acl/evaluate-batch', mutation: false);
        $authority = $this->authority($operation, static function (WireCall $call) use ($allowed, $pointer, $status): WireResult {
            self::assertNull($call->idempotencyKey);
            $payload = $call->payload();
            self::assertSame([Fixture::ATTACHMENT], $payload->node_ids);
            self::assertSame('download', $payload->ability);
            self::assertSame(self::POINTER, $payload->pointer);

            return WireResult::applied((object) ['allowed_ids' => $allowed, 'pointer' => $pointer, 'scan_status' => $status]);
        });

        if (!$grant) {
            $this->expectException(DomainProblem::class);
            $this->expectExceptionMessage('Attachment access denied.');
        }
        $authority->authorizeDownload(self::access(), self::POINTER);
    }

    public static function downloadDecisions(): iterable
    {
        yield 'clean and allowed' => [[Fixture::ATTACHMENT], self::POINTER, 'clean', true];
        yield 'ACL revoked' => [[], self::POINTER, 'clean', false];
        yield 'quarantined' => [[Fixture::ATTACHMENT], self::POINTER, 'quarantined', false];
        yield 'node permission without clean revision proof' => [[Fixture::ATTACHMENT], null, null, false];
    }

    /** @param Closure(WireCall): WireResult $handler */
    private function authority(WireOperation $operation, Closure $handler): WireVaulterMediaAuthority
    {
        $keys = $this->createStub(KeyRingInterface::class);
        $keys->method('signingKey')->willReturn(new WireKey('active', str_repeat('k', 32)));
        $keys->method('verificationKey')->willReturn(new WireKey('active', str_repeat('k', 32)));
        $cells = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];
        $comms = new WireHeaderConfig('FlexCrm', 'messenger', $cells, 'central', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode');
        $files = new WireProtocol(new WireHeaderConfig('FlexCrm', 'files', $cells, 'central', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode'), $keys, nonceStore: new InMemoryRingNonceStore());
        $transport = new ContractDouble(new DoubleServer($files, $operation, $handler));
        $client = new WireClient(new WireProtocol($comms, $keys), $transport, static fn (): array => []);
        $voice = new S3VoiceReader('', 'us-east-1', new FileSecrets(''), new ConnectionHygiene($this->createStub(DatabaseManager::class)));

        return new WireVaulterMediaAuthority(new MessengerWireClient($client, $comms), $voice);
    }

    private static function access(): MessengerAccess
    {
        $access = Fixture::access();
        return new MessengerAccess($access->scope, false, $access->capabilities, [
            'account_id' => Fixture::ACCOUNT, 'incarnation' => $access->scope->incarnation,
            'company_id' => Fixture::COMPANY_A, 'company_mode' => 'scoped', 'actor_id' => Fixture::ACTOR,
            'active_role_id' => Fixture::ROLE, 'active_role_slug' => 'sales_manager', 'role_revision' => 1,
            'policy_epoch' => 1, 'access_epoch' => 1, 'org_epoch' => 1, 'issuer_cell' => 'messenger',
            'audience_cell' => 'files', 'issued_at_unix_ms' => 0, 'nonce' => '0000000000000000', 'hop_count' => 0,
        ]);
    }
}
