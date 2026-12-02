<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Unit;

use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\Tests\Support\ScriptedConnection;
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\WireResult;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WireCommandIdempotencyTest extends TestCase
{
    public function testReplayMismatchContendedLockAndScopeBeforeHandler(): void
    {
        $f = new F();
        $db = $this->createMock(ConnectionInterface::class);
        $script = new ScriptedConnection($db);
        $authorizer = $this->createMock(AuthorizerInterface::class);
        $authorizer->expects(self::exactly(2))->method('authorize')->willReturn(new AuthzSnapshot(42, 3, 17, 5));
        $fence = $this->createMock(EpochFenceReaderInterface::class);
        $fence->expects(self::once())->method('assertCurrent');
        $kernel = new WireKernel(
            $f->protocol(), $db, new WireCommandStore('integration', 'test_wire_commands', false),
            $authorizer, $fence, F::scope(...),
        );

        $handled = 0;
        $handler = static function (WireCall $call) use (&$handled): WireResult {
            ++$handled;
            return WireResult::applied($call->payload());
        };
        $sender = $f->protocol(F::CALLER_CELL);
        $request = $f->request(body: '{"b":2,"a":1}');
        $script->lockAvailable = false;
        $busy = $kernel->handle($request, F::operation(), $handler);
        self::assertSame(409, $busy->status);
        self::assertSame('1', $busy->headers['Retry-After'] ?? null);
        self::assertSame('no-store', $busy->headers['Cache-Control'] ?? null);
        self::assertSame('command_in_progress', $sender->verifyResponse($request, F::TARGET_CELL, $busy)->result->problem->error_code ?? null);
        self::assertNull($script->record);
        self::assertSame('rollback', end($script->events));

        $script->lockAvailable = true;
        $applied = $kernel->handle($request, F::operation(), $handler);
        self::assertFalse($sender->verifyResponse($request, F::TARGET_CELL, $applied)->replayed);
        self::assertNotNull($script->record);

        $same = $f->request(body: ' { "a" : 1, "b" : 2 } ');
        $replayed = $kernel->handle($same, F::operation(), $handler);
        self::assertSame('true', $replayed->headers['AppWire-Replayed'] ?? null);
        $receipt = $sender->verifyResponse($same, F::TARGET_CELL, $replayed);
        self::assertTrue($receipt->replayed);
        self::assertSame(1, $receipt->result->data->a ?? null);

        $different = $f->request(body: '{"a":3,"b":2}');
        $r = $sender->verifyResponse($different, F::TARGET_CELL, $kernel->handle($different, F::operation(), $handler));
        self::assertSame('idempotency_payload_mismatch', $r->result->problem->error_code ?? null);

        $otherActor = $f->request(body: $request->body, context: $f->context(['actor_id' => F::ACCOUNT_2]));
        $r = $sender->verifyResponse($otherActor, F::TARGET_CELL, $kernel->handle($otherActor, F::operation(), $handler));
        self::assertSame('idempotency_scope_mismatch', $r->result->problem->error_code ?? null);

        $script->bindingOk = false;
        $r = $sender->verifyResponse($request, F::TARGET_CELL, $kernel->handle($request, F::operation(), $handler));
        self::assertSame(403, $r->result->status);
        self::assertSame('invalid_tenant_binding', $r->result->problem->error_code ?? null);
        self::assertSame(1, $handled);
        self::assertSame(0, $script->level);
    }

    /** @return iterable<string, array{bool}> */
    public static function raceCases(): iterable
    {
        yield 'commits between observe and lock' => [false];
        yield 'conflict discovered by insert' => [true];
    }

    #[DataProvider('raceCases')]
    public function testRacesReturnTheOriginalReceiptAndNeverCommitDuplicateEffects(bool $duringInsert): void
    {
        $f = new F();
        $db = $this->createMock(ConnectionInterface::class);
        $script = new ScriptedConnection($db);
        $authorizer = $this->createStub(AuthorizerInterface::class);
        $authorizer->method('authorize')->willReturn(new AuthzSnapshot(42, 3, 17, 5));
        $fence = $this->createStub(EpochFenceReaderInterface::class);
        $hookCount = 0;
        $kernel = new WireKernel(
            $f->protocol(), $db, new WireCommandStore('integration', 'test_wire_commands', false), $authorizer, $fence,
            F::scope(...), static function () use (&$hookCount): void { ++$hookCount; },
        );
        $request = $f->request();
        $op = F::operation();
        self::assertSame(202, $kernel->handle($request, $op, static fn (): WireResult => WireResult::applied((object) ['original' => true], 202))->status);
        self::assertNotNull($script->record);
        $record = $script->record;
        $script->record = null;
        $script->events = [];
        if ($duringInsert) {
            $script->insertConflict = $record;
        } else {
            $script->concurrentRecord = $record;
        }

        $handlerCount = 0;
        $response = $kernel->handle($request, $op, static function () use (&$handlerCount): WireResult {
            ++$handlerCount;
            return WireResult::applied((object) ['original' => false]);
        });
        $receipt = $f->protocol(F::CALLER_CELL)->verifyResponse($request, F::TARGET_CELL, $response);

        self::assertTrue($receipt->replayed);
        self::assertSame(202, $receipt->result->status);
        self::assertTrue($receipt->result->data->original ?? false);
        self::assertSame(1, $hookCount);
        self::assertSame($duringInsert ? 1 : 0, $handlerCount);
        self::assertSame($duringInsert ? 'rollback' : 'commit', end($script->events));
        self::assertSame(0, $script->level);
    }

    public function testSharedControlLockIncludesAccountAndTenantDatabaseLockDoesNot(): void
    {
        $fixture = new F();
        $one = $fixture->protocol()->verifyRequest($fixture->request(), F::operation());
        $two = $fixture->protocol()->verifyRequest($fixture->request(context: $fixture->context(['account_id' => F::ACCOUNT_2])), F::operation());

        $tenant = new WireCommandStore('integration', 'test_wire_commands', false);
        self::assertSame($tenant->lockKey($one), $tenant->lockKey($two));
        $shared = new WireCommandStore('integration', 'test_wire_commands', true);
        self::assertNotSame($shared->lockKey($one), $shared->lockKey($two));
    }
}
