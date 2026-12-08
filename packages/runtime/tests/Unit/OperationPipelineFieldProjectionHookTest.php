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
use FlexChassis\Runtime\Operations\FieldProjectionHook;
use FlexChassis\Runtime\Operations\NullFieldProjectionHook;
use FlexChassis\Runtime\Operations\OperationChannel;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\OperationRequestEnvelope;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use FlexChassis\Runtime\Operations\PipelineHooks;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Verifies neutral Ring 0 `FieldProjectionHook` integration inside `OperationPipeline` (ADR-N01, ADR-N03, S17).
 */
final class OperationPipelineFieldProjectionHookTest extends TestCase
{
    private const int NOW_NS = 20_000_000_000_000;

    private FieldProjectionHookFakeConnection $db;

    /** @var list<string> */
    private array $trace = [];

    private int $handlerCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = new FieldProjectionHookFakeConnection();
        $this->trace = [];
        $this->handlerCalls = 0;
    }

    public function testPositiveAssertInputWritableRunsInTx0BeforeTx1AndProjectOutputRunsAfterTx1(): void
    {
        $hook = new class($this->db) implements FieldProjectionHook {
            /** @var list<string> */
            public array $hookTrace = [];

            /** @var list<bool> */
            public array $exportFlags = [];

            public function __construct(
                private FieldProjectionHookFakeConnection $db,
            ) {}

            public function assertInputWritable(CompiledOperationSpec $op, array|object $input, object $ctx): void
            {
                $this->hookTrace[] = 'HookAssertWritable@'.$this->db->transactionLevel().':begins='.$this->db->begins;
            }

            public function projectOutput(
                CompiledOperationSpec $op,
                array $payload,
                object $ctx,
                bool $isExportContext = false,
            ): array {
                $this->hookTrace[] = 'HookProjectOutput@'.$this->db->transactionLevel().':commits='.$this->db->commits;
                $this->exportFlags[] = $isExportContext;
                unset($payload['hidden_cost']);
                if (array_key_exists('masked_tax_id', $payload)) {
                    $payload['masked_tax_id'] = '77****9012';
                }

                return $payload;
            }
        };

        $pipeline = $this->pipeline($hook);
        $result = $pipeline->execute(
            $this->spec(mutation: true),
            $this->envelope('{"title":"Order #1"}', idempotencyKey: 'key-1'),
        );

        self::assertSame(['FlsWrite@0', 'Handler@1', 'FlsRead@0'], $this->trace);
        self::assertSame([
            'HookAssertWritable@0:begins=0',
            'HookProjectOutput@0:commits=1',
        ], $hook->hookTrace);
        self::assertSame([false], $hook->exportFlags);
        self::assertSame(1, $this->db->begins);
        self::assertSame(1, $this->db->commits);
        self::assertSame(0, $this->db->transactionLevel());
        self::assertArrayNotHasKey('hidden_cost', $result->payload);
        self::assertSame('77****9012', $result->payload['masked_tax_id']);
        self::assertSame('Order #1', $result->payload['title']);
    }

    public function testPositiveMcpAndExportOperationsPassIsExportContextTrueBeforeChannelProjection(): void
    {
        $hook = new class implements FieldProjectionHook {
            /** @var list<bool> */
            public array $exportFlags = [];

            public function assertInputWritable(CompiledOperationSpec $op, array|object $input, object $ctx): void {}

            public function projectOutput(
                CompiledOperationSpec $op,
                array $payload,
                object $ctx,
                bool $isExportContext = false,
            ): array {
                $this->exportFlags[] = $isExportContext;
                unset($payload['hidden_cost']);
                if (array_key_exists('masked_tax_id', $payload)) {
                    $payload['masked_tax_id'] = '77****9012';
                }

                return $payload;
            }
        };

        $pipeline = $this->pipeline($hook);

        $mcpResult = $pipeline->execute(
            $this->spec(mutation: false),
            $this->envelope('{"title":"Order #2"}', channel: OperationChannel::MCP),
        );

        self::assertNotNull($mcpResult->mcpResult);
        $structured = $mcpResult->mcpResult['structuredContent'] ?? null;
        self::assertIsArray($structured);
        self::assertArrayNotHasKey('hidden_cost', $structured);
        self::assertSame('77****9012', $structured['masked_tax_id'] ?? null);
        $content = $mcpResult->mcpResult['content'] ?? null;
        self::assertIsArray($content);
        $firstBlock = $content[0] ?? null;
        self::assertIsArray($firstBlock);
        self::assertStringNotContainsString('hidden_cost', (string) ($firstBlock['text'] ?? ''));
        self::assertStringNotContainsString('999999', (string) ($firstBlock['text'] ?? ''));

        $exportSpec = $this->spec(mutation: false, rest: [
            'method' => 'POST',
            'path' => '/api/v1/orders/items/export',
            'successStatus' => 200,
            'export' => true,
        ]);
        $exportResult = $pipeline->execute($exportSpec, $this->envelope('{"title":"Order #3"}'));
        self::assertArrayNotHasKey('hidden_cost', $exportResult->payload);

        self::assertSame([true, true], $hook->exportFlags);
    }

    public function testPositiveNullFieldProjectionHookLeavesPayloadUntouched(): void
    {
        $pipeline = $this->pipeline(new NullFieldProjectionHook());
        $result = $pipeline->execute(
            $this->spec(mutation: false),
            $this->envelope('{"title":"Order #4"}'),
        );

        self::assertSame(200, $result->httpStatus);
        self::assertSame('999999', $result->payload['hidden_cost']);
        self::assertSame('7707089012', $result->payload['masked_tax_id']);
    }

    public function testNegativeAssertInputWritableRejectionAbortsInTx0WithZeroDbTransactions(): void
    {
        $hook = new class($this->db) implements FieldProjectionHook {
            public int $projectCalls = 0;

            public function __construct(
                private FieldProjectionHookFakeConnection $db,
            ) {}

            public function assertInputWritable(CompiledOperationSpec $op, array|object $input, object $ctx): void
            {
                if ($this->db->transactionLevel() !== 0) {
                    throw new RuntimeException('Expected Tx0 transaction level 0.');
                }

                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'policy.field_write_denied',
                    detail: 'Field is not writable.',
                );
            }

            public function projectOutput(
                CompiledOperationSpec $op,
                array $payload,
                object $ctx,
                bool $isExportContext = false,
            ): array {
                $this->projectCalls++;

                return $payload;
            }
        };

        $pipeline = $this->pipeline($hook);

        try {
            $result = $pipeline->execute(
                $this->spec(mutation: true),
                $this->envelope('{"title":"Order #5","hidden_cost":"999999"}', idempotencyKey: 'key-5'),
            );
            self::fail('Expected write denial in Tx0, got status '.$result->httpStatus);
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('policy.field_write_denied', $problem->errorCode);
        }

        self::assertSame(0, $this->db->begins, 'Tx1 must never open when assertInputWritable fails.');
        self::assertSame(0, $this->db->cteQueries, 'Zero DB queries must execute before write eligibility denial.');
        self::assertSame(0, $this->handlerCalls, 'Operation handler must never run on Tx0 write denial.');
        self::assertSame(0, $hook->projectCalls, 'Output projection must not run on aborted Tx0.');
    }

    public function testRing0FieldProjectionFilesAreStrictlyProductNeutralS17(): void
    {
        $opsDir = dirname(__DIR__, 2).'/src/Operations';
        $files = [
            $opsDir.'/FieldProjectionHook.php',
            $opsDir.'/NullFieldProjectionHook.php',
            $opsDir.'/OperationPipeline.php',
        ];

        $forbidden = '/(?<![A-Za-z0-9_])(?:flexcrm|company_id|vaulter|comms|cns|aifina|Access|Sales)(?![A-Za-z0-9_])/i';

        foreach ($files as $file) {
            self::assertFileExists($file);
            $content = (string) file_get_contents($file);
            self::assertSame(
                0,
                preg_match($forbidden, $content),
                sprintf('S17 neutrality violation detected in "%s".', basename($file)),
            );
        }
    }

    /**
     * @param array<string, mixed>|null $rest
     */
    private function spec(bool $mutation, ?array $rest = null): CompiledOperationSpec
    {
        return new CompiledOperationSpec(
            operationId: 'orders.items.update',
            handlerClass: 'Orders\\UpdateItemAction',
            inputClass: 'Orders\\UpdateItemInput',
            outputClass: 'Orders\\ItemOutput',
            mutation: $mutation,
            idempotencyPolicy: $mutation ? 'required_24h' : 'read_only',
            hitlPolicy: 'none',
            transactional: true,
            defaultTimeoutMs: 5_000,
            rest: $rest ?? ['method' => 'POST', 'path' => '/api/v1/orders/items', 'successStatus' => $mutation ? 200 : 200],
            inputSchema: ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]],
        );
    }

    private function envelope(string $body, OperationChannel $channel = OperationChannel::REST, ?string $idempotencyKey = null): OperationRequestEnvelope
    {
        return new OperationRequestEnvelope(
            channel: $channel,
            rawJsonBody: $body,
            routeParams: [],
            queryParams: [],
            headers: [],
            traceId: '1af7651916cd43dd8448eb211c80319d',
            deadlineMonotonicNs: self::NOW_NS + 2_000 * 1_000_000,
            idempotencyKey: $idempotencyKey,
        );
    }

    private function pipeline(FieldProjectionHook $fieldProjectionHook): OperationPipeline
    {
        $db = $this->db;
        $record = function (string $step) use ($db): void {
            $this->trace[] = $step.'@'.$db->transactionLevel();
        };

        $handler = new class($record, function (): void { $this->handlerCalls++; }) {
            public function __construct(private Closure $record, private Closure $count) {}

            /** @return array<string, mixed> */
            #[\NoDiscard]
            public function execute(object $input, object $context): array
            {
                ($this->record)('Handler');
                ($this->count)();

                return [
                    'id' => 'item-1',
                    'title' => $input->title ?? 'Untitled',
                    'hidden_cost' => '999999',
                    'masked_tax_id' => '7707089012',
                ];
            }
        };

        $hooks = new PipelineHooks(
            schemaValidatorFn: static function (array $decoded, array $schema): void {},
            scopeResolverFn: static fn (OperationRequestEnvelope $envelope, CompiledOperationSpec $spec): ScopeContext => new ScopeContext(
                gucPrefix: 'tenant',
                accountId: 'acc-1',
                incarnation: 'inc-1',
                scopeId: 'scope-1',
                scopeMode: ScopeMode::Scoped,
                visibleScopeIds: ['scope-1'],
                actorId: 'user-1',
                activeRoleId: 'role-1',
                searchPath: SchemaSearchPath::from('orders,ext'),
            ),
            tariffGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            permissionGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded): void {},
            flsWriteGuardFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded) use ($record): void {
                $record('FlsWrite');
            },
            confirmationGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded, ?string $ticket): void {},
            rateLimiterFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            epochFenceVerifierFn: static function (ConnectionInterface $tx, ScopeContext $scope): void {},
            idempotencyFenceFn: static fn (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest): ?OperationResultEnvelope => null,
            idempotencyStoreFn: static function (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest, OperationResultEnvelope $result): void {},
            inputHydratorFn: static fn (string $class, array $input): object => (object) $input,
            handlerResolverFn: static fn (string $class): object => $handler,
            flsReadProjectorFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $raw) use ($record): array {
                $record('FlsRead');

                return $raw;
            },
            dirtySetSignalerFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            monotonicClockNsFn: static fn (): int => self::NOW_NS,
        );

        return new OperationPipeline(
            hooks: $hooks,
            connection: $db,
            fieldProjectionHook: $fieldProjectionHook,
        );
    }
}

/**
 * Isolated fake DB connection for `OperationPipelineFieldProjectionHookTest`.
 */
final class FieldProjectionHookFakeConnection implements ConnectionInterface
{
    public int $level = 0;
    public int $begins = 0;
    public int $commits = 0;
    public int $rollbacks = 0;
    public int $cteQueries = 0;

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
        $this->cteQueries++;

        return ['binding_ok' => true, 'backend_pid' => 7777];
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
        return 'fake_runtime';
    }
}
