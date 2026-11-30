<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Unit;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\Tests\Support\ScriptedConnection;
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireResult;
use Illuminate\Database\ConnectionInterface;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WireKernelEpochDriftTest extends TestCase
{
    /** @return iterable<string, array{int, int, int}> */
    public static function driftCases(): iterable
    {
        yield 'no drift' => [0, 202, 1];
        yield 'retry succeeds' => [1, 202, 2];
        yield 'second drift fails' => [2, 409, 2];
    }

    #[DataProvider('driftCases')]
    public function testEpochDriftRollsBackAndReauthorizesAtMostOnce(int $drifts, int $status, int $attempts): void
    {
        $f = new F();
        $db = $this->createMock(ConnectionInterface::class);
        $script = new ScriptedConnection($db);
        $checks = 0;
        $currentEpoch = 42;
        $authorized = [];

        $authorizer = $this->createMock(AuthorizerInterface::class);
        $authorizer->expects(self::exactly($attempts))->method('authorize')->willReturnCallback(
            static function (WireCall $call, ScopeContext $scope) use ($script, &$authorized, &$currentEpoch): AuthzSnapshot {
                self::assertSame(0, $script->level);
                self::assertSame($call->context->accountId, $scope->accountId);
                $script->events[] = 'authorize';
                $authorized[] = $currentEpoch;

                return new AuthzSnapshot($currentEpoch, 3, 17, 5);
            },
        );
        $fence = $this->createMock(EpochFenceReaderInterface::class);
        $fence->expects(self::exactly($attempts))->method('assertCurrent')->willReturnCallback(
            static function (ConnectionInterface $transaction, WireCall $call, AuthzSnapshot $snapshot) use (
                $db, $script, $drifts, &$checks, &$currentEpoch,
            ): void {
                self::assertSame($db, $transaction);
                self::assertSame(1, $script->level);
                $script->events[] = 'fence';
                if (++$checks <= $drifts) {
                    ++$currentEpoch;
                }
                if ($snapshot->policyEpoch !== $currentEpoch) {
                    $error = new PDOException('Test fence changed.');
                    $error->errorInfo = ['P0001', 7, "ERROR:  stale_authz_fence\nCONTEXT:  test fence"];
                    throw $error;
                }
                self::assertSame($call->context->roleRevision, $snapshot->activeRoleVersion);
            },
        );

        $hookCalls = 0;
        $kernel = new WireKernel(
            $f->protocol(), $db, new WireCommandStore('integration', 'test_wire_commands', false),
            $authorizer, $fence, F::scope(...),
            static function () use ($script, &$hookCalls): void {
                self::assertSame(0, $script->level);
                ++$hookCalls;
                $script->events[] = 'after commit';
                throw new RuntimeException('Notification service test failure.');
            },
        );
        $handler = static function (WireCall $call, ConnectionInterface $connection) use ($db, $script): WireResult {
            self::assertSame($db, $connection);
            self::assertSame(1, $script->level);
            $script->events[] = 'handler';

            return WireResult::applied($call->payload(), 202, 17);
        };
        $request = $f->request(151);
        $response = $kernel->handle($request, F::operation(), $handler);
        $receipt = $f->protocol('office-files')->verifyResponse($request, 'crm-core', $response);

        self::assertSame($status, $receipt->result->status);
        self::assertFalse($receipt->replayed);
        self::assertSame(range(42, 42 + $attempts - 1), $authorized);
        self::assertSame(array_fill(0, $attempts + 1, 1), $script->timeouts);
        self::assertSame($drifts, count(array_keys($script->events, 'rollback', true)));
        self::assertSame(0, $script->level);
        $expectedEvents = ['begin', 'read only', 'scope', 'timeout', 'observe', 'same backend', 'commit'];
        for ($i = 0; $i < $attempts; ++$i) {
            array_push($expectedEvents, 'authorize', 'begin', 'read committed', 'scope', 'timeout', 'lock', 'observe', 'fence');
            if ($i < $drifts) {
                $expectedEvents[] = 'rollback';
            }
        }
        if ($status === 202) {
            array_push($expectedEvents, 'handler', 'remember', 'same backend', 'commit', 'after commit');
            self::assertSame(1, $hookCalls);
            self::assertSame(17, $receipt->result->revision);
            self::assertNotNull($script->record);
        } else {
            self::assertSame(0, $hookCalls);
            self::assertSame('wire_policy_epoch_changed', $receipt->result->problem->error_code ?? null);
            self::assertNull($script->record);
        }
        self::assertSame($expectedEvents, $script->events);
    }

    public function testFailedDomainHandlerRollsBackWithoutRemembering(): void
    {
        $f = new F();
        $db = $this->createMock(ConnectionInterface::class);
        $script = new ScriptedConnection($db);
        $authorizer = $this->createStub(AuthorizerInterface::class);
        $authorizer->method('authorize')->willReturn(new AuthzSnapshot(42, 3, 17, 5));
        $kernel = new WireKernel(
            $f->protocol(), $db, new WireCommandStore('integration', 'test_wire_commands', false),
            $authorizer, $this->createStub(EpochFenceReaderInterface::class), F::scope(...),
        );

        $request = $f->request();
        $response = $kernel->handle(
            $request, F::operation(),
            static fn (): never => throw new WireError('resource_unavailable', 503, 'Resource temporarily unavailable.', true),
        );
        $receipt = $f->protocol('office-files')->verifyResponse($request, 'crm-core', $response);
        self::assertSame(503, $receipt->result->status);
        self::assertSame('resource_unavailable', $receipt->result->problem->error_code ?? null);
        self::assertNull($script->record);
        self::assertSame('rollback', end($script->events));
    }
}
