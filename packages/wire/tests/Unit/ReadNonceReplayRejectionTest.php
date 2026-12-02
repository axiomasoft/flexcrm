<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Unit;

use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\NonceReplayStoreInterface;
use FlexChassis\Wire\Signing\RedisNonceReplayStore;
use FlexChassis\Wire\Signing\WireSignatureVerifier;
use FlexChassis\Wire\Tests\Support\ScriptedConnection;
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use Redis;
use RuntimeException;

final class ReadNonceReplayRejectionTest extends TestCase
{
    public function testFirstReadSucceedsAndSecondReadWithinSkewWindowIsRejectedAsReplay(): void
    {
        $f = new F();
        $ns = 1_000_000_000;
        $ring = new InMemoryRingNonceStore(maxEntries: 64, nowNs: static function () use (&$ns): int {
            return $ns;
        });

        $db = $this->createMock(ConnectionInterface::class);
        new ScriptedConnection($db);
        $authz = $this->createStub(AuthorizerInterface::class);
        $authz->method('authorize')->willReturn(new AuthzSnapshot(42, 3, 17, 5));
        $fence = $this->createStub(EpochFenceReaderInterface::class);

        $receiver = $f->protocol(F::TARGET_CELL, F::NOW, $ring);
        $sender = $f->protocol(F::CALLER_CELL, F::NOW);
        $kernel = new WireKernel(
            $receiver,
            $db,
            new WireCommandStore('integration', 'test_wire_commands', false),
            $authz,
            $fence,
            F::scope(...),
        );

        $readOp = new WireOperation('records.item.get', 'POST', '/internal/v1/records/items/get', mutation: false);
        $readReq = $sender->request($readOp, $f->context(), F::OPERATION_ID, null, '{"id":1}', 500, F::TRACE);

        $handled = 0;
        $handler = static function () use (&$handled): WireResult {
            ++$handled;

            return WireResult::applied((object) ['ok' => true]);
        };

        $firstResponse = $kernel->handle($readReq, $readOp, $handler);
        $firstReceipt = $sender->verifyResponse($readReq, F::TARGET_CELL, $firstResponse);
        self::assertSame(200, $firstReceipt->result->status);
        self::assertSame(WireOutcome::Applied, $firstReceipt->result->outcome);
        self::assertSame(1, $handled);

        // Replay 15 seconds later (within ±30s skew window and 65s TTL).
        $ns += 15_000 * 1_000_000;
        $replayResponse = $kernel->handle($readReq, $readOp, $handler);
        $replayReceipt = $sender->verifyResponse($readReq, F::TARGET_CELL, $replayResponse);

        self::assertSame(409, $replayReceipt->result->status);
        self::assertSame(WireOutcome::NotApplied, $replayReceipt->result->outcome);
        self::assertSame('replay_detected', $replayReceipt->result->problem->error_code ?? null);
        self::assertFalse($replayReceipt->result->problem->retryable ?? true);
        self::assertSame(1, $handled);

        // After 65s TTL expires, ring allows the original nonce to be reclaimed.
        $rawContext = $readReq->header('AppWire-Context');
        self::assertIsString($rawContext);
        $decodedContext = json_decode(base64_decode(strtr($rawContext, '-_', '+/'), true) ?: '', true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedContext);
        $originalNonce = $decodedContext['nonce'] ?? null;
        self::assertIsString($originalNonce);
        $namespace = F::TARGET_CELL.':'.F::CALLER_CELL;

        $ns += (WireSignatureVerifier::NONCE_TTL_MS - 15_000) * 1_000_000 - 1;
        self::assertFalse($ring->claimOnce($namespace, $originalNonce, WireSignatureVerifier::NONCE_TTL_MS));

        $ns += 1;
        self::assertTrue($ring->claimOnce($namespace, $originalNonce, WireSignatureVerifier::NONCE_TTL_MS));
    }

    public function testFullInMemoryNonceRingFailsClosedWithoutEvictingLiveNonces(): void
    {
        $ns = 1_000_000_000;
        $ring = new InMemoryRingNonceStore(maxEntries: 2, nowNs: static function () use (&$ns): int {
            return $ns;
        });

        self::assertTrue($ring->claimOnce('app-b:app-a', 'nonce-1', WireSignatureVerifier::NONCE_TTL_MS));
        self::assertTrue($ring->claimOnce('app-b:app-a', 'nonce-2', WireSignatureVerifier::NONCE_TTL_MS));

        // Ring is full of unexpired entries: must throw instead of evicting nonce-1.
        try {
            $ring->claimOnce('app-b:app-a', 'nonce-3', WireSignatureVerifier::NONCE_TTL_MS);
            self::fail('Expected RuntimeException when in-memory nonce ring is full.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('capacity', strtolower($e->getMessage()));
        }

        // Live nonces remain protected against replay within the 65s window.
        self::assertFalse($ring->claimOnce('app-b:app-a', 'nonce-1', WireSignatureVerifier::NONCE_TTL_MS));
        self::assertFalse($ring->claimOnce('app-b:app-a', 'nonce-2', WireSignatureVerifier::NONCE_TTL_MS));

        // Caller via WireKernel receives signed retryable 503 replay_guard_unavailable.
        $f = new F();
        $sender = $f->protocol(F::CALLER_CELL);
        $receiver = $f->protocol(F::TARGET_CELL, F::NOW, $ring);
        $readOp = F::operation(mutation: false);
        $readReq = $sender->request($readOp, $f->context(), F::OPERATION_ID, null, '{}', 500, F::TRACE);
        $kernel = new WireKernel(
            $receiver,
            new SQLiteConnection(new PDO('sqlite::memory:')),
            new WireCommandStore('integration', 'test_wire_commands', false),
            $this->createStub(AuthorizerInterface::class),
            $this->createStub(EpochFenceReaderInterface::class),
            F::scope(...),
        );

        $res = $kernel->handle($readReq, $readOp, static fn (): WireResult => self::fail('Handler must not run when ring is full.'));
        $receipt = $sender->verifyResponse($readReq, F::TARGET_CELL, $res);
        self::assertSame(503, $receipt->result->status);
        self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome);
        self::assertSame('replay_guard_unavailable', $receipt->result->problem->error_code ?? null);
        self::assertTrue($receipt->result->problem->retryable ?? false);

        // Once expired, slots are freed and both new and original nonces can be claimed again.
        $ns += WireSignatureVerifier::NONCE_TTL_MS * 1_000_000;
        self::assertTrue($ring->claimOnce('app-b:app-a', 'nonce-3', WireSignatureVerifier::NONCE_TTL_MS));
        self::assertTrue($ring->claimOnce('app-b:app-a', 'nonce-1', WireSignatureVerifier::NONCE_TTL_MS));
    }

    public function testMissingOrFailingNonceStoreFailsClosedWithRetryable503(): void
    {
        $f = new F();
        $sender = $f->protocol(F::CALLER_CELL);
        $readOp = F::operation(mutation: false);
        $readReq = $sender->request($readOp, $f->context(), F::OPERATION_ID, null, '{}', 500, F::TRACE);

        // Case 1: null store when requireReadReplayProtection = true.
        $nullStoreProtocol = new \FlexChassis\Wire\WireProtocol(
            $f->headerConfig(F::TARGET_CELL),
            $f,
            static fn (): int => F::NOW,
            static fn (): int => 0,
            nonceStore: null,
            requireReadReplayProtection: true,
        );
        $kernelWithNull = new WireKernel(
            $nullStoreProtocol,
            new SQLiteConnection(new PDO('sqlite::memory:')),
            new WireCommandStore('integration', 'test_wire_commands', false),
            $this->createStub(AuthorizerInterface::class),
            $this->createStub(EpochFenceReaderInterface::class),
            F::scope(...),
        );
        $resNull = $kernelWithNull->handle($readReq, $readOp, static fn (): WireResult => WireResult::applied());
        $recNull = $sender->verifyResponse($readReq, F::TARGET_CELL, $resNull);
        self::assertSame(503, $recNull->result->status);
        self::assertSame(WireOutcome::NotApplied, $recNull->result->outcome);
        self::assertSame('replay_guard_unavailable', $recNull->result->problem->error_code ?? null);
        self::assertTrue($recNull->result->problem->retryable ?? false);

        // Case 2: throwing store.
        $throwingStore = new class implements NonceReplayStoreInterface {
            public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool
            {
                throw new RuntimeException('Redis cluster down');
            }
        };
        $throwingProtocol = $f->protocol(F::TARGET_CELL, F::NOW, $throwingStore);
        $kernelThrowing = new WireKernel(
            $throwingProtocol,
            new SQLiteConnection(new PDO('sqlite::memory:')),
            new WireCommandStore('integration', 'test_wire_commands', false),
            $this->createStub(AuthorizerInterface::class),
            $this->createStub(EpochFenceReaderInterface::class),
            F::scope(...),
        );
        $resThrow = $kernelThrowing->handle($readReq, $readOp, static fn (): WireResult => WireResult::applied());
        $recThrow = $sender->verifyResponse($readReq, F::TARGET_CELL, $resThrow);
        self::assertSame(503, $recThrow->result->status);
        self::assertSame(WireOutcome::NotApplied, $recThrow->result->outcome);
        self::assertSame('replay_guard_unavailable', $recThrow->result->problem->error_code ?? null);
        self::assertTrue($recThrow->result->problem->retryable ?? false);
    }

    public function testInvalidSignatureOrDigestNeverTouchesNonceReplayStore(): void
    {
        $f = new F();
        $claimsCount = 0;
        $spyStore = new class($claimsCount) implements NonceReplayStoreInterface {
            public function __construct(private int &$calls) {}

            public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool
            {
                ++$this->calls;

                return true;
            }
        };

        $receiver = $f->protocol(F::TARGET_CELL, F::NOW, $spyStore);
        $sender = $f->protocol(F::CALLER_CELL);
        $readOp = F::operation(mutation: false);
        $validRead = $sender->request($readOp, $f->context(), F::OPERATION_ID, null, '{"q":1}', 500, F::TRACE);

        $forgedSig = F::header($validRead, 'AppWire-Signature', 'v1;kid=active;sig='.str_repeat('f', 64));
        try {
            $receiver->verifyRequest($forgedSig, $readOp);
            self::fail('Expected invalid_signature.');
        } catch (\FlexChassis\Wire\WireError $error) {
            self::assertSame('invalid_signature', $error->errorCode);
        }
        self::assertSame(0, $claimsCount);

        $tamperedBody = new WireRequest($validRead->method, $validRead->path, $validRead->headers, '{"q":2}');
        try {
            $receiver->verifyRequest($tamperedBody, $readOp);
            self::fail('Expected content_digest_mismatch.');
        } catch (\FlexChassis\Wire\WireError $error) {
            self::assertSame('content_digest_mismatch', $error->errorCode);
        }
        self::assertSame(0, $claimsCount);
    }

    public function testRedisNonceReplayStoreSetNxPxAndLastErrorHandling(): void
    {
        if (!class_exists(Redis::class)) {
            self::assertTrue(interface_exists(NonceReplayStoreInterface::class));

            return;
        }

        $redis = $this->createMock(Redis::class);
        $calls = [];
        $lastErrors = [null, null, 'LOADING Redis is loading the dataset in memory'];
        $results = [true, false, false];
        $cleared = 0;

        $redis->method('clearLastError')->willReturnCallback(static function () use (&$cleared): bool {
            ++$cleared;

            return true;
        });
        $redis->method('set')->willReturnCallback(
            static function (string $key, mixed $value, mixed $options) use (&$calls, &$results): bool {
                $calls[] = [$key, $value, $options];

                return array_shift($results) ?? false;
            },
        );
        $redis->method('getLastError')->willReturnCallback(static function () use (&$lastErrors): ?string {
            return array_shift($lastErrors);
        });

        // Shift initial null for first replay check: first call returns true (doesn't call getLastError),
        // second call returns false with null error, third call returns false with LOADING error.
        $lastErrors = [null, 'LOADING Redis is loading the dataset in memory'];

        $store = new RedisNonceReplayStore($redis);
        self::assertTrue($store->claimOnce('app-b:app-a', '0011223344556677', 65_000));
        self::assertFalse($store->claimOnce('app-b:app-a', '0011223344556677', 65_000));
        self::assertSame(['wire:nonce:v1:app-b:app-a:0011223344556677', '1', ['NX', 'PX' => 65_000]], $calls[0]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Redis nonce replay store error: LOADING');
        $store->claimOnce('app-b:app-a', '8899aabbccddeeff', 65_000);
    }
}
