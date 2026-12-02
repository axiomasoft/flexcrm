<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Services\Omnichannel\ExternalMessageGuard;
use FlexCrm\Modules\Messenger\Infrastructure\Omnichannel\OmnichannelEgressWorker;
use FlexCrm\Modules\Messenger\Infrastructure\Realtime\{FlexCrmChannelNamer, ResilientReverbRealtimePublisher};
use FlexCrm\Modules\Messenger\Presentation\Broadcasting\ChannelAuthorizationService;
use FlexCrm\Modules\Notifications\Domain\RealtimePrincipal;
use Illuminate\Database\{ConnectionInterface, DatabaseManager};
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use ReflectionClass;

final class WhisperFourBarriersAndReverbLuaCbTest extends TestCase
{
    public function testOmnichannelEgressBarriersDdlEnforcesImmutableVisibilityAndCompositeForeignKey(): void
    {
        self::assertStringContainsString('trg_forbid_message_visibility_mutation', OmnichannelEgressWorker::BARRIERS_DDL);
        self::assertStringContainsString("ERRCODE = '42501'", OmnichannelEgressWorker::BARRIERS_DDL);
        self::assertStringContainsString("CHECK (message_visibility = 'external_client')", OmnichannelEgressWorker::BARRIERS_DDL);
        self::assertStringContainsString('FOREIGN KEY (company_id, message_id, message_visibility)', OmnichannelEgressWorker::BARRIERS_DDL);
    }

    public function testOmnichannelWorkerRejectsForgedWhisperWithoutCallingTransport(): void
    {
        $db = $this->createStub(ConnectionInterface::class);
        $db->method('transactionLevel')->willReturn(0);
        $updatedStates = [];
        $claimRow = (object) [
            'id' => Uuid::uuid7()->toString(),
            'company_id' => Uuid::uuid7()->toString(),
            'message_id' => Uuid::uuid7()->toString(),
            'message_visibility' => 'internal_whisper',
            'payload_json' => '{"metadata":{"message_kind":"omni.internal_whisper","visibility":"internal","egress_eligible":false}}',
        ];
        $db->method('transaction')->willReturnCallback(static fn (callable $work): mixed => $work());
        $db->method('update')->willReturnCallback(static function (string $sql, array $bindings) use (&$updatedStates): int {
            if (isset($bindings[0]) && is_string($bindings[0])) {
                $updatedStates[] = $bindings[0];
            }

            return 1;
        });
        $db->method('selectOne')->willReturn($claimRow);

        $dbManager = $this->createStub(DatabaseManager::class);
        $dbManager->method('getConnections')->willReturn([$db]);

        $worker = new OmnichannelEgressWorker(
            new ExternalMessageGuard($this->createStub(LoggerInterface::class)),
            new ConnectionHygiene($dbManager),
        );

        $delivered = false;
        try {
            $worker->processNext($db, static function () use (&$delivered): void {
                $delivered = true;
            });
            self::fail('Forged internal whisper reached external transport.');
        } catch (\Throwable) {
            self::assertFalse($delivered);
            self::assertSame(['dead_letter'], $updatedStates);
        }
    }

    public function testResilientReverbPublisherHasZeroInMemoryBreakerStateAndEnforcesRedisKeyPrefix(): void
    {
        $ref = new ReflectionClass(ResilientReverbRealtimePublisher::class);
        foreach ($ref->getProperties() as $prop) {
            self::assertNotContains($prop->getName(), ['failures', 'probeAfter', 'openUntil', 'breakerState']);
        }
        self::assertSame('msg:sys:cb:reverb_primary', ResilientReverbRealtimePublisher::CB_KEY);
        self::assertSame(5, ResilientReverbRealtimePublisher::FAILURE_THRESHOLD);
        self::assertSame(15_000, ResilientReverbRealtimePublisher::OPEN_WINDOW_MS);
        self::assertSame(3_000, ResilientReverbRealtimePublisher::PROBE_LEASE_MS);
        self::assertStringContainsString('ERR CROSS_ACCOUNT_KEY_VIOLATION', ResilientReverbRealtimePublisher::SCOPED_KEY_GUARD_LUA);
    }

    public function testChannelAuthorizationServiceSignsAccountPrefixedIdentityAndChannelAuth(): void
    {
        $secretFile = sys_get_temp_dir().'/reverb-secret-'.bin2hex(random_bytes(4));
        file_put_contents($secretFile, "super-secret-value\n");
        try {
            $account = Uuid::uuid7()->toString();
            $company = Uuid::uuid7()->toString();
            $actor = Uuid::uuid7()->toString();
            $role = Uuid::uuid7()->toString();
            $scope = new ScopeContext(
                'flexcrm',
                $account,
                'inc-1',
                $company,
                ScopeMode::Scoped,
                [$company],
                $actor,
                $role,
                SchemaSearchPath::from(['messenger', 'ext', 'pg_temp']),
                verifyBinding: true,
                scopeGucNoun: 'company',
                binding: new TenantBindingExpectation($account, 'inc-1', '1'),
            );
            $principal = new RealtimePrincipal($scope, str_repeat('a', 64));
            $namer = new FlexCrmChannelNamer(
                new class($account) implements \Chatom\Spaces\Contracts\TenantContext {
                    public function __construct(private string $account) {}

                    public function current(): \Chatom\Spaces\Data\TenantKey
                    {
                        return \Chatom\Spaces\Data\TenantKey::from($this->account);
                    }
                },
                static fn (): int => 1,
            );

            $service = new ChannelAuthorizationService($namer, 'app-key', $secretFile);
            $signin = $service->authorizeUserSignin($principal, '12345.67890', 3);
            $decoded = json_decode($signin['user_data'], true, flags: JSON_THROW_ON_ERROR);

            self::assertSame("{$account}:{$actor}", $decoded['id']);
            self::assertSame(
                'app-key:'.hash_hmac('sha256', '12345.67890::user::'.$signin['user_data'], 'super-secret-value'),
                $signin['auth'],
            );
        } finally {
            @unlink($secretFile);
        }
    }
}
