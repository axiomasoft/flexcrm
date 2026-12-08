<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\OperationChannel;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\OperationRequestEnvelope;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use FlexChassis\Runtime\Operations\PipelineHooks;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OperationPipelineThreePhaseTest extends TestCase
{
    private const int NOW_NS = 10_000_000_000_000;

    private OperationPipelineFakeConnection $db;

    /** @var list<string> */
    private array $trace = [];

    /** @var array<string, array{digest: string, result: OperationResultEnvelope}> */
    private array $receipts = [];

    private int $handlerCalls = 0;

    protected function setUp(): void
    {
        $this->db = new OperationPipelineFakeConnection();
        $this->trace = [];
        $this->receipts = [];
        $this->handlerCalls = 0;
    }

    public function testPositiveStrictThreePhaseOrderWithTransactionLevels(): void
    {
        $pipeline = $this->pipeline();

        $result = $pipeline->execute(
            $this->spec(mutation: true, hitl: OperationPipeline::HITL_CONFIRMATION_GATE),
            $this->envelope('{"title":"Deal","amount":100}', idempotencyKey: 'key-1'),
        );

        self::assertSame([
            'Schema@0', 'Scope@0', 'TariffGate@0', 'Permission@0', 'FlsWrite@0', 'ConfirmationGate@0', 'RateLimit@0',
            'EpochFence@1', 'IdempotencyFence@1', 'Handler@1', 'IdempotencyStore@1',
            'FlsRead@0', 'DirtySet@0',
        ], $this->trace);
        self::assertSame(201, $result->httpStatus);
        self::assertFalse($result->replayed);
        self::assertSame(['id' => 'deal-1', 'title' => 'Deal', 'secret_margin' => '***'], $result->payload);
        self::assertSame(1, $this->db->begins);
        self::assertSame(1, $this->db->commits);
        self::assertSame(0, $this->db->transactionLevel());
        self::assertSame(1, $this->db->cteQueries, 'Tx1 starts with exactly one 1-RTT tenant CTE.');
    }

    public function testPositiveIdempotentReplayReturnsStoredReceiptWithoutHandler(): void
    {
        $pipeline = $this->pipeline();
        $spec = $this->spec(mutation: true);

        $first = $pipeline->execute($spec, $this->envelope('{"title":"Deal","amount":100}', idempotencyKey: 'key-2'));
        $second = $pipeline->execute($spec, $this->envelope('{"amount":100,"title":"Deal"}', idempotencyKey: 'key-2'));

        self::assertFalse($first->replayed);
        self::assertTrue($second->replayed);
        self::assertSame(1, $this->handlerCalls, 'The replay must not invoke execute() again.');
        self::assertSame($first->payload, $second->payload);
        self::assertSame(1, array_count_values($this->trace)['DirtySet@0'] ?? 0, 'Replays do not re-signal the dirty set.');
    }

    /** @return iterable<string, array{string, OperationChannel}> */
    public static function requiredIdempotencyPolicies(): iterable
    {
        yield '24 hours' => ['required_jcs_24h', OperationChannel::REST];
        yield '7 days' => ['required_jcs_7d', OperationChannel::WIRE];
        yield '30 days' => ['required_jcs_30d', OperationChannel::MCP];
        yield 'legacy 24 hours' => ['required_24h', OperationChannel::IN_PROCESS];
    }

    #[DataProvider('requiredIdempotencyPolicies')]
    public function testRequiredKeyIsCheckedBeforeConfirmationAndExecution(string $policy, OperationChannel $channel): void
    {
        $spec = $this->spec(mutation: true, hitl: OperationPipeline::HITL_CONFIRMATION_GATE, idempotency: $policy);

        try {
            $result = $this->pipeline()->execute($spec, $this->envelope('{"title":"Deal"}', channel: $channel));
            self::fail('Mutation without its required key returned '.$result->httpStatus);
        } catch (DomainProblem $problem) {
            self::assertSame('protocol.idempotency_key_required', $problem->errorCode);
            self::assertSame(400, $problem->httpStatus());
            self::assertFalse($problem->isRetryable());
        }

        self::assertNotContains('ConfirmationGate@0', $this->trace);
        self::assertSame(0, $this->db->begins);
        self::assertSame(0, $this->handlerCalls);
    }

    public function testOptionalMutationCanRunUnkeyedAndReplayAKeyedCall(): void
    {
        $pipeline = $this->pipeline();
        $spec = $this->spec(mutation: true, idempotency: 'optional');
        $withoutKey = $pipeline->execute($spec, $this->envelope('{}'));
        $withKey = $this->envelope('{}', idempotencyKey: 'key-optional');
        $first = $pipeline->execute($spec, $withKey);
        $replay = $pipeline->execute($spec, $withKey);

        self::assertFalse($withoutKey->replayed);
        self::assertFalse($first->replayed);
        self::assertTrue($replay->replayed);
        self::assertSame(2, $this->handlerCalls);
        self::assertCount(1, $this->receipts);
    }

    public function testPositiveIdempotentReplayAppliesCurrentChannelSuccessStatus(): void
    {
        $pipeline = $this->pipeline();
        $spec = $this->spec(mutation: true);

        $firstMcp = $pipeline->execute(
            $spec,
            $this->envelope('{"title":"Deal","amount":100}', channel: OperationChannel::MCP, idempotencyKey: 'key-cross-1'),
        );
        self::assertSame(200, $firstMcp->httpStatus);
        self::assertFalse($firstMcp->replayed);

        $replayedRest = $pipeline->execute(
            $spec,
            $this->envelope('{"amount":100,"title":"Deal"}', channel: OperationChannel::REST, idempotencyKey: 'key-cross-1'),
        );
        self::assertSame(201, $replayedRest->httpStatus, 'REST replay must use REST successStatus 201 even after MCP 200.');
        self::assertTrue($replayedRest->replayed);
        self::assertNull($replayedRest->mcpResult);

        $firstRest = $pipeline->execute(
            $spec,
            $this->envelope('{"title":"Deal","amount":100}', channel: OperationChannel::REST, idempotencyKey: 'key-cross-2'),
        );
        self::assertSame(201, $firstRest->httpStatus);

        $replayedMcp = $pipeline->execute(
            $spec,
            $this->envelope('{"title":"Deal","amount":100}', channel: OperationChannel::MCP, idempotencyKey: 'key-cross-2'),
        );
        self::assertSame(200, $replayedMcp->httpStatus, 'MCP replay must use MCP status 200 even after REST 201.');
        self::assertTrue($replayedMcp->replayed);
        self::assertNotNull($replayedMcp->mcpResult);
        self::assertFalse($replayedMcp->mcpResult['isError']);
        self::assertSame(2, $this->handlerCalls);
    }

    public function testPositiveGetReadAllowsEmptyBodyWithRouteParameters(): void
    {
        $spec = new CompiledOperationSpec(
            operationId: 'sales.deals.get',
            handlerClass: 'Sales\\GetDealAction',
            inputClass: 'Sales\\GetDealInput',
            outputClass: 'Sales\\DealOutput',
            mutation: false,
            idempotencyPolicy: 'read_only',
            hitlPolicy: 'none',
            transactional: true,
            defaultTimeoutMs: 5_000,
            rest: ['method' => 'GET', 'path' => '/api/v1/sales/deals/{dealId}', 'successStatus' => 200],
            inputSchema: ['type' => 'object', 'properties' => ['dealId' => ['type' => 'string']]],
        );

        $result = $this->pipeline()->execute(
            $spec,
            $this->envelope('', routeParams: ['dealId' => 'deal-42']),
        );

        self::assertSame(200, $result->httpStatus);
    }

    public function testPositiveMcpChannelProjectsStructuredAndTextContentAfterFls(): void
    {
        $result = $this->pipeline()->execute(
            $this->spec(mutation: false),
            $this->envelope('{"title":"Deal"}', channel: OperationChannel::MCP),
        );

        self::assertNotNull($result->mcpResult);
        self::assertFalse($result->mcpResult['isError']);
        self::assertSame(['id' => 'deal-1', 'title' => 'Deal', 'secret_margin' => '***'], $result->mcpResult['structuredContent']);
        self::assertSame(
            json_encode(['id' => 'deal-1', 'title' => 'Deal', 'secret_margin' => '***'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $result->mcpResult['content'][0]['text'],
        );
        self::assertStringNotContainsString('42.5', $result->mcpResult['content'][0]['text']);
        self::assertSame('text', $result->mcpResult['content'][0]['type']);
    }

    public function testPositiveRouteParametersAreBoundIntoInput(): void
    {
        $captured = null;
        $pipeline = $this->pipeline(hydrator: static function (string $class, array $input) use (&$captured): object {
            $captured = $input;

            return (object) $input;
        });

        $result = $pipeline->execute(
            $this->spec(mutation: false),
            $this->envelope('{"title":"Deal"}', routeParams: ['dealId' => 'deal-9']),
        );

        self::assertSame(['title' => 'Deal', 'dealId' => 'deal-9'], $captured);
        self::assertSame(200, $result->httpStatus);
    }

    public function testNegativeEmptyBodyRejectedOnMutationInTx0WithoutTransaction(): void
    {
        $spec = new CompiledOperationSpec(
            operationId: 'sales.deals.touch',
            handlerClass: 'Sales\\TouchDealAction',
            inputClass: 'Sales\\TouchDealInput',
            outputClass: 'Sales\\DealOutput',
            mutation: true,
            idempotencyPolicy: 'required_24h',
            hitlPolicy: 'none',
            transactional: true,
            defaultTimeoutMs: 5_000,
            rest: ['method' => 'POST', 'path' => '/api/v1/sales/deals/touch', 'successStatus' => 200],
            inputSchema: ['type' => 'object', 'properties' => []],
        );

        try {
            $result = $this->pipeline()->execute($spec, $this->envelope('', idempotencyKey: 'key-empty'));
            self::fail('Empty body on mutation must be rejected, got status '.$result->httpStatus);
        } catch (DomainProblem $problem) {
            self::assertSame(400, $problem->httpStatus());
            self::assertSame('protocol.invalid_json_syntax', $problem->errorCode);
        }

        self::assertSame(0, $this->db->begins);
        self::assertSame(0, $this->handlerCalls);
        self::assertSame([], $this->trace);
    }

    public function testNegativeDuplicateJsonKeyRejectedInTx0WithoutTransaction(): void
    {
        try {
            $result = $this->pipeline()->execute($this->spec(mutation: true), $this->envelope('{"title":"a","title":"b"}'));
            self::fail('Duplicate keys must be rejected, got status '.$result->httpStatus);
        } catch (DomainProblem $problem) {
            self::assertSame(400, $problem->httpStatus());
            self::assertSame('protocol.invalid_json_duplicate_key', $problem->errorCode);
        }

        self::assertSame(0, $this->db->begins);
        self::assertSame([], $this->trace);
    }

    public function testNegativeWireBudgetBelowReceiverReserveIsDeadlineExceeded(): void
    {
        try {
            $result = $this->pipeline()->execute(
                $this->spec(mutation: false),
                $this->envelope('{}', channel: OperationChannel::WIRE, remainingMs: 150),
            );
            self::fail('A 150ms Wire budget must be rejected, got status '.$result->httpStatus);
        } catch (DomainProblem $problem) {
            self::assertSame('protocol.deadline_exceeded', $problem->errorCode);
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertTrue($problem->isRetryable());
        }

        self::assertSame(0, $this->db->begins);
        self::assertSame([], $this->trace);

        $admitted = $this->pipeline()->execute(
            $this->spec(mutation: false),
            $this->envelope('{}', channel: OperationChannel::WIRE, remainingMs: 151),
        );
        self::assertSame(200, $admitted->httpStatus);
    }

    public function testNegativeExpiredRestDeadlineIsRejected(): void
    {
        $this->expectException(DomainProblem::class);
        $this->expectExceptionMessage('deadline');

        $result = $this->pipeline()->execute($this->spec(mutation: false), $this->envelope('{}', remainingMs: 0));
        self::fail('Expired deadline accepted with status '.$result->httpStatus);
    }

    /** @return iterable<string, array{string}> */
    public static function tx0Gates(): iterable
    {
        yield 'tariff gate (no AppSeat)' => ['TariffGate'];
        yield 'permission gate' => ['Permission'];
        yield 'FLS write guard' => ['FlsWrite'];
        yield 'confirmation gate' => ['ConfirmationGate'];
    }

    #[DataProvider('tx0Gates')]
    public function testNegativeGateDenialAbortsInTx0WithZeroTransactions(string $gate): void
    {
        $pipeline = $this->pipeline(deny: $gate);

        try {
            $result = $pipeline->execute(
                $this->spec(mutation: true, hitl: OperationPipeline::HITL_CONFIRMATION_GATE),
                $this->envelope('{"title":"Deal"}', idempotencyKey: 'key-gate'),
            );
            self::fail('Gate denial must abort, got status '.$result->httpStatus);
        } catch (DomainProblem $problem) {
            self::assertSame('gate.denied_'.strtolower($gate), $problem->errorCode);
        }

        self::assertSame(0, $this->db->begins);
        self::assertSame(0, $this->handlerCalls);
        self::assertNotContains('EpochFence@1', $this->trace);
    }

    public function testNegativeConcurrentAdvisoryLockReturnsCommandInProgress(): void
    {
        $this->db->advisoryLockAvailable = false;

        try {
            $result = $this->pipeline()->execute($this->spec(mutation: true), $this->envelope('{"title":"Deal"}', idempotencyKey: 'key-3'));
            self::fail('Contention must be rejected, got status '.$result->httpStatus);
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('protocol.command_in_progress', $problem->errorCode);
        }

        self::assertSame(0, $this->handlerCalls);
        self::assertSame(1, $this->db->rollbacks);
        self::assertSame(0, $this->db->transactionLevel());
        self::assertContains('pg_try_advisory_xact_lock', $this->db->statements);
    }

    public function testNegativeJcsDigestMismatchReturnsPayloadMismatch(): void
    {
        $pipeline = $this->pipeline();
        $spec = $this->spec(mutation: true);
        $first = $pipeline->execute($spec, $this->envelope('{"title":"Deal"}', idempotencyKey: 'key-4'));
        self::assertFalse($first->replayed);

        try {
            $result = $pipeline->execute($spec, $this->envelope('{"title":"Other"}', idempotencyKey: 'key-4'));
            self::fail('Digest mismatch must be rejected, got status '.$result->httpStatus);
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('protocol.idempotency_payload_mismatch', $problem->errorCode);
        }

        self::assertSame(1, $this->handlerCalls);
    }

    public function testNegativeRedisFailureAfterCommitDoesNotBecome500(): void
    {
        $pipeline = $this->pipeline(dirtySetFailure: new RuntimeException('Redis connection refused'));

        $result = $pipeline->execute($this->spec(mutation: true), $this->envelope('{"title":"Deal"}', idempotencyKey: 'key-5'));

        self::assertSame(201, $result->httpStatus);
        self::assertSame(1, $this->db->commits);
        self::assertSame(0, $this->db->rollbacks);
        self::assertContains('DirtySet@0', $this->trace);
    }

    private function spec(bool $mutation, string $hitl = 'none', ?string $idempotency = null): CompiledOperationSpec
    {
        return new CompiledOperationSpec(
            operationId: 'sales.deals.create',
            handlerClass: 'Sales\\CreateDealAction',
            inputClass: 'Sales\\CreateDealInput',
            outputClass: 'Sales\\DealOutput',
            mutation: $mutation,
            idempotencyPolicy: $idempotency ?? ($mutation ? 'required_jcs_24h' : 'none'),
            hitlPolicy: $hitl,
            transactional: true,
            defaultTimeoutMs: 5_000,
            rest: ['method' => 'POST', 'path' => '/api/v1/sales/deals', 'successStatus' => $mutation ? 201 : 200],
            inputSchema: ['type' => 'object', 'properties' => ['title' => ['type' => 'string'], 'amount' => ['type' => 'integer']]],
        );
    }

    /** @param array<string, string> $routeParams */
    private function envelope(
        string $body,
        OperationChannel $channel = OperationChannel::REST,
        int $remainingMs = 2_000,
        ?string $idempotencyKey = null,
        array $routeParams = [],
    ): OperationRequestEnvelope {
        return new OperationRequestEnvelope(
            channel: $channel,
            rawJsonBody: $body,
            routeParams: $routeParams,
            queryParams: [],
            headers: [],
            traceId: '0af7651916cd43dd8448eb211c80319c',
            deadlineMonotonicNs: self::NOW_NS + $remainingMs * 1_000_000,
            idempotencyKey: $idempotencyKey,
        );
    }

    /**
     * @param (Closure(string, array<array-key, mixed>): object)|null $hydrator
     */
    private function pipeline(?string $deny = null, ?RuntimeException $dirtySetFailure = null, ?Closure $hydrator = null): OperationPipeline
    {
        $db = $this->db;
        $record = function (string $step) use ($db): void {
            $this->trace[] = $step.'@'.$db->transactionLevel();
        };
        $gate = static function (string $name) use ($record, $deny): void {
            $record($name);
            if ($deny === $name) {
                throw new DomainProblem(ProblemCategory::Authorization, 'gate.denied_'.strtolower($name), 'Denied.');
            }
        };
        $handler = new class($record, function (): void { $this->handlerCalls++; }) {
            public function __construct(private Closure $record, private Closure $count) {}

            /** @return array<string, mixed> */
            #[\NoDiscard]
            public function execute(object $input, object $context): array
            {
                ($this->record)('Handler');
                ($this->count)();

                return ['id' => 'deal-1', 'title' => $input->title ?? null, 'secret_margin' => 42.5, 'internal_note' => 'hidden'];
            }
        };

        $hooks = new PipelineHooks(
            schemaValidatorFn: static function (array $decoded, array $schema) use ($record): void {
                $record('Schema');
            },
            scopeResolverFn: static function (OperationRequestEnvelope $envelope, CompiledOperationSpec $spec) use ($record): ScopeContext {
                $record('Scope');

                return new ScopeContext(
                    gucPrefix: 'app',
                    accountId: 'acc-1',
                    incarnation: 'inc-1',
                    scopeId: 'scope-1',
                    scopeMode: ScopeMode::Scoped,
                    visibleScopeIds: ['scope-1'],
                    actorId: 'user-1',
                    activeRoleId: 'role-1',
                    searchPath: SchemaSearchPath::from('sales,ext'),
                );
            },
            tariffGateFn: static fn (ScopeContext $scope, CompiledOperationSpec $spec) => $gate('TariffGate'),
            permissionGateFn: static fn (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded) => $gate('Permission'),
            flsWriteGuardFn: static fn (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded) => $gate('FlsWrite'),
            confirmationGateFn: static fn (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded, ?string $ticket) => $gate('ConfirmationGate'),
            rateLimiterFn: static fn (ScopeContext $scope, CompiledOperationSpec $spec) => $gate('RateLimit'),
            epochFenceVerifierFn: static fn (ConnectionInterface $tx, ScopeContext $scope) => $record('EpochFence'),
            idempotencyFenceFn: function (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest) use ($record): ?OperationResultEnvelope {
                $record('IdempotencyFence');
                $locked = $tx->selectOne('pg_try_advisory_xact_lock', [$scope->accountId, $spec->operationId, $key]);
                if (($locked['locked'] ?? false) !== true) {
                    throw OperationPipeline::commandInProgress();
                }
                $receipt = $this->receipts[$key] ?? null;
                if ($receipt === null) {
                    return null;
                }
                if (! hash_equals($receipt['digest'], $digest)) {
                    throw OperationPipeline::idempotencyPayloadMismatch();
                }

                return $receipt['result'];
            },
            idempotencyStoreFn: function (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest, OperationResultEnvelope $result) use ($record): void {
                $record('IdempotencyStore');
                self::assertStringStartsWith('jcs-sha256-v1:', $digest);
                $this->receipts[$key] = ['digest' => $digest, 'result' => $result];
            },
            inputHydratorFn: $hydrator ?? static fn (string $class, array $input): object => (object) $input,
            handlerResolverFn: static fn (string $class): object => $handler,
            flsReadProjectorFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $raw) use ($record): array {
                $record('FlsRead');
                unset($raw['internal_note']);
                if (array_key_exists('secret_margin', $raw)) {
                    $raw['secret_margin'] = '***';
                }

                return $raw;
            },
            dirtySetSignalerFn: static function (ScopeContext $scope, CompiledOperationSpec $spec) use ($record, $dirtySetFailure): void {
                $record('DirtySet');
                if ($dirtySetFailure !== null) {
                    throw $dirtySetFailure;
                }
            },
            monotonicClockNsFn: static fn (): int => self::NOW_NS,
        );

        return new OperationPipeline($hooks, $db);
    }
}

/**
 * Minimal in-memory connection tracking transaction depth, CTE round-trips and advisory locks.
 */
final class OperationPipelineFakeConnection implements ConnectionInterface
{
    public int $level = 0;

    public int $begins = 0;

    public int $commits = 0;

    public int $rollbacks = 0;

    public int $cteQueries = 0;

    public bool $advisoryLockAvailable = true;

    /** @var list<string> */
    public array $statements = [];

    public function table($table, $as = null)
    {
        throw new RuntimeException('Not supported.');
    }

    public function raw($value)
    {
        throw new RuntimeException('Not supported.');
    }

    public function selectOne($query, $bindings = [], $useReadPdo = true)
    {
        $this->statements[] = (string) $query;
        if ($query === 'pg_try_advisory_xact_lock') {
            if ($this->level < 1) {
                throw new RuntimeException('Transaction-scoped advisory locks require an open transaction.');
            }

            return ['locked' => $this->advisoryLockAvailable];
        }
        $this->cteQueries++;

        return ['binding_ok' => true, 'backend_pid' => 4242];
    }

    public function scalar($query, $bindings = [], $useReadPdo = true)
    {
        return null;
    }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        return [];
    }

    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        yield from [];
    }

    public function insert($query, $bindings = [])
    {
        return true;
    }

    public function update($query, $bindings = [])
    {
        return 0;
    }

    public function delete($query, $bindings = [])
    {
        return 0;
    }

    public function statement($query, $bindings = [])
    {
        $this->statements[] = (string) $query;

        return true;
    }

    public function affectingStatement($query, $bindings = [])
    {
        return 0;
    }

    public function unprepared($query)
    {
        return true;
    }

    public function prepareBindings(array $bindings)
    {
        return $bindings;
    }

    public function transaction(Closure $callback, $attempts = 1)
    {
        throw new RuntimeException('Not supported.');
    }

    public function beginTransaction()
    {
        $this->level++;
        $this->begins++;
    }

    public function commit()
    {
        $this->level--;
        $this->commits++;
    }

    public function rollBack()
    {
        $this->level = max(0, $this->level - 1);
        $this->rollbacks++;
    }

    public function transactionLevel()
    {
        return $this->level;
    }

    public function pretend(Closure $callback)
    {
        return [];
    }

    public function getDatabaseName()
    {
        return 'fake';
    }
}
