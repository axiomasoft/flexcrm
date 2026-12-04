<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\Operation;

/**
 * Asynchronous `AgentRuntime` worker step loop (`ADR-N33`):
 * - Hard recursion ceiling `max_steps_per_run = 12`.
 * - Checks per-tenant and per-run Redis kill-switch BEFORE EVERY step and BEFORE EVERY model call.
 * - Checks monotonic `WireDeadlineBudget >= 201ms` (`S03`) before every step and tool dispatch.
 * - Invokes tools **in-process** via `WireOperationMcpExecutor` (`0` HTTP requests to `POST /mcp`).
 * - Delivers AST blocks (`agentools.ai-citation`, `artifact-ref`, `action-ref`) strictly via
 *   `ChatomWireBridgeAdapter` (`ai_agt` + Wire `POST /internal/v1/messenger/messages/append-structured-blocks`).
 */
final readonly class AgentRunLoopService
{
    public const int MAX_STEPS_PER_RUN = 12;
    public const int MIN_WIRE_DEADLINE_MS = Operation::MIN_TIMEOUT_MS; // 201ms

    /**
     * @param Closure(string, string): array{tenant_killed: bool, run_killed: bool} $killSwitchReader
     *        `(string $accountId, string $runId): array{tenant_killed: bool, run_killed: bool}`
     * @param Closure(array<string, mixed>, int, list<array<string, mixed>>, int, int): array<string, mixed> $modelTurnInvoker
     *        `(array $runContext, int $step, array $transcript, int $deadlineNs, int $nowNs): array`
     * @param Closure(array<string, mixed>, string, array<string, mixed>, int, int, ?string, bool): array<string, mixed> $inProcessToolExecutor
     *        In-process wrapper over `WireOperationMcpExecutor::execute(...)` (`0` HTTP loopback to `/mcp`)
     * @param Closure(string, string, string, array<string, mixed>): void $runStepPersister
     * @param Closure(string, string, string, string, int, ?string): void $runStatusUpdater
     * @param Closure(array<string, mixed>, string, string, string, list<array<string, mixed>>, int, int): array<string, mixed> $chatomBlockDeliverer
     * @param Closure(): int $monotonicClockNs
     */
    public function __construct(
        private Closure $killSwitchReader,
        private Closure $modelTurnInvoker,
        private Closure $inProcessToolExecutor,
        private Closure $runStepPersister,
        private Closure $runStatusUpdater,
        private Closure $chatomBlockDeliverer,
        private Closure $monotonicClockNs,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /**
     * Executes up to `max_steps_per_run = 12` steps of an asynchronous agent run.
     *
     * @param array<string, mixed> $runContext
     * @return array{
     *   run_id: string,
     *   status: string,
     *   steps_executed: int,
     *   max_steps: int,
     *   in_process_tool_calls: int,
     *   http_mcp_loopback_calls: int,
     *   kill_switch_checks: int,
     *   terminal_code: ?string,
     *   final_text: ?string,
     *   pending_gate: ?array<string, mixed>,
     *   delivered_blocks: ?array<string, mixed>
     * }
     */
    #[\NoDiscard]
    public function executeRun(
        array $runContext,
        int $deadlineMonotonicNs,
        int $maxSteps = self::MAX_STEPS_PER_RUN,
    ): array {
        if ($maxSteps < 1 || $maxSteps > self::MAX_STEPS_PER_RUN) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_max_steps',
                detail: sprintf('max_steps_per_run must be within [1..%d]; got %d.', self::MAX_STEPS_PER_RUN, $maxSteps),
                httpStatusOverride: 422,
            );
        }

        $accountId = (string) ($runContext['account_id'] ?? '');
        $companyId = (string) ($runContext['company_id'] ?? '');
        $runId = (string) ($runContext['run_id'] ?? '');
        $threadId = (string) ($runContext['thread_id'] ?? $runId);
        $messageId = (string) ($runContext['message_id'] ?? $runId);

        if ($accountId === '' || $companyId === '' || $runId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_run_context',
                detail: 'AgentRunLoopService requires non-empty account_id, company_id, and run_id.',
                httpStatusOverride: 422,
            );
        }

        /** @var list<array<string, mixed>> $transcript */
        $transcript = is_array($runContext['initial_messages'] ?? null) ? array_values($runContext['initial_messages']) : [];
        $stepsExecuted = 0;
        $inProcessToolCalls = 0;
        $killSwitchChecks = 0;

        ($this->runStatusUpdater)($accountId, $companyId, $runId, 'running', 0, null);

        for ($step = 1; $step <= $maxSteps; ++$step) {
            // S03: Monotonic WireDeadlineBudget >= 201ms check before each step
            $nowNs = ($this->monotonicClockNs)();
            $this->assertDeadlineBudget($deadlineMonotonicNs, $nowNs);

            // Check 1: Redis kill-switch BEFORE step
            ++$killSwitchChecks;
            $killBeforeStep = ($this->killSwitchReader)($accountId, $runId);
            if ($killBeforeStep['tenant_killed'] || $killBeforeStep['run_killed']) {
                $terminal = $killBeforeStep['tenant_killed'] ? 'tenant_kill_switch' : 'run_kill_switch';
                ($this->runStatusUpdater)($accountId, $companyId, $runId, 'cancelled', $stepsExecuted, $terminal);

                return [
                    'run_id' => $runId,
                    'status' => 'cancelled',
                    'steps_executed' => $stepsExecuted,
                    'max_steps' => $maxSteps,
                    'in_process_tool_calls' => $inProcessToolCalls,
                    'http_mcp_loopback_calls' => 0,
                    'kill_switch_checks' => $killSwitchChecks,
                    'terminal_code' => $terminal,
                    'final_text' => null,
                    'pending_gate' => null,
                    'delivered_blocks' => null,
                ];
            }

            // Check 2: Redis kill-switch immediately BEFORE model invocation
            ++$killSwitchChecks;
            $killBeforeModel = ($this->killSwitchReader)($accountId, $runId);
            if ($killBeforeModel['tenant_killed'] || $killBeforeModel['run_killed']) {
                $terminal = $killBeforeModel['tenant_killed'] ? 'tenant_kill_switch' : 'run_kill_switch';
                ($this->runStatusUpdater)($accountId, $companyId, $runId, 'cancelled', $stepsExecuted, $terminal);

                return [
                    'run_id' => $runId,
                    'status' => 'cancelled',
                    'steps_executed' => $stepsExecuted,
                    'max_steps' => $maxSteps,
                    'in_process_tool_calls' => $inProcessToolCalls,
                    'http_mcp_loopback_calls' => 0,
                    'kill_switch_checks' => $killSwitchChecks,
                    'terminal_code' => $terminal,
                    'final_text' => null,
                    'pending_gate' => null,
                    'delivered_blocks' => null,
                ];
            }

            $turn = ($this->modelTurnInvoker)($runContext, $step, $transcript, $deadlineMonotonicNs, $nowNs);
            $stepsExecuted = $step;
            $turnType = (string) ($turn['type'] ?? 'final');

            ($this->runStepPersister)($accountId, $companyId, $runId, [
                'step_number' => $step,
                'step_kind' => $turnType === 'tool_call' ? 'tool_call' : 'final',
                'tool_name' => is_string($turn['tool_name'] ?? null) ? $turn['tool_name'] : null,
                'dispatch_id' => is_string($turn['dispatch_id'] ?? null) ? $turn['dispatch_id'] : null,
                'status' => 'recorded',
                'payload_sha256' => hash('sha256', $this->jcs->canonicalizeValue($turn, zeroFloat: true)),
            ]);

            if ($turnType === 'final') {
                $deliveredBlocks = null;
                if (isset($turn['ast_blocks']) && is_array($turn['ast_blocks']) && $turn['ast_blocks'] !== []) {
                    /** @var list<array<string, mixed>> $blocks */
                    $blocks = array_values($turn['ast_blocks']);
                    $deliveredBlocks = ($this->chatomBlockDeliverer)(
                        $runContext,
                        $runId,
                        $threadId,
                        $messageId,
                        $blocks,
                        $deadlineMonotonicNs,
                        ($this->monotonicClockNs)(),
                    );
                }

                ($this->runStatusUpdater)($accountId, $companyId, $runId, 'completed', $stepsExecuted, 'completed');

                return [
                    'run_id' => $runId,
                    'status' => 'completed',
                    'steps_executed' => $stepsExecuted,
                    'max_steps' => $maxSteps,
                    'in_process_tool_calls' => $inProcessToolCalls,
                    'http_mcp_loopback_calls' => 0,
                    'kill_switch_checks' => $killSwitchChecks,
                    'terminal_code' => 'completed',
                    'final_text' => is_string($turn['text'] ?? null) ? $turn['text'] : '',
                    'pending_gate' => null,
                    'delivered_blocks' => $deliveredBlocks,
                ];
            }

            if ($turnType === 'tool_call') {
                $toolNowNs = ($this->monotonicClockNs)();
                $this->assertDeadlineBudget($deadlineMonotonicNs, $toolNowNs);

                $toolName = is_string($turn['tool_name'] ?? null) ? $turn['tool_name'] : '';
                /** @var array<string, mixed> $toolArgs */
                $toolArgs = is_array($turn['arguments'] ?? null) ? $turn['arguments'] : [];
                $approvalTicket = is_string($turn['approval_ticket'] ?? null) ? $turn['approval_ticket'] : null;
                $explicitTaintAck = ($turn['explicit_taint_ack'] ?? false) === true;

                // In-process call to WireOperationMcpExecutor (`0` HTTP requests to POST /mcp)
                $toolResult = ($this->inProcessToolExecutor)(
                    $runContext,
                    $toolName,
                    $toolArgs,
                    $deadlineMonotonicNs,
                    $toolNowNs,
                    $approvalTicket,
                    $explicitTaintAck,
                );
                ++$inProcessToolCalls;

                if (($toolResult['resultType'] ?? null) === 'input_required') {
                    /** @var array<string, mixed> $pendingGate */
                    $pendingGate = is_array($toolResult['inputRequired'] ?? null)
                        ? $toolResult['inputRequired']
                        : $toolResult;
                    ($this->runStatusUpdater)($accountId, $companyId, $runId, 'waiting_confirmation', $stepsExecuted, null);

                    return [
                        'run_id' => $runId,
                        'status' => 'waiting_confirmation',
                        'steps_executed' => $stepsExecuted,
                        'max_steps' => $maxSteps,
                        'in_process_tool_calls' => $inProcessToolCalls,
                        'http_mcp_loopback_calls' => 0,
                        'kill_switch_checks' => $killSwitchChecks,
                        'terminal_code' => null,
                        'final_text' => null,
                        'pending_gate' => $pendingGate,
                        'delivered_blocks' => null,
                    ];
                }

                $transcript[] = [
                    'role' => 'tool',
                    'tool_name' => $toolName,
                    'result' => $toolResult['structuredContent'] ?? $toolResult,
                ];

                continue;
            }

            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_model_turn_type',
                detail: sprintf('Unsupported AgentRunLoopService model turn type "%s".', $turnType),
                httpStatusOverride: 422,
            );
        }

        // Hard ceiling reached (`max_steps_per_run = 12`)
        ($this->runStatusUpdater)($accountId, $companyId, $runId, 'max_steps_exceeded', $stepsExecuted, 'max_steps_exceeded');

        return [
            'run_id' => $runId,
            'status' => 'max_steps_exceeded',
            'steps_executed' => $stepsExecuted,
            'max_steps' => $maxSteps,
            'in_process_tool_calls' => $inProcessToolCalls,
            'http_mcp_loopback_calls' => 0,
            'kill_switch_checks' => $killSwitchChecks,
            'terminal_code' => 'max_steps_exceeded',
            'final_text' => null,
            'pending_gate' => null,
            'delivered_blocks' => null,
        ];
    }

    private function assertDeadlineBudget(int $deadlineMonotonicNs, int $nowMonotonicNs): void
    {
        $remainingNs = $deadlineMonotonicNs - $nowMonotonicNs;
        $remainingMs = $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
        if ($remainingMs < self::MIN_WIRE_DEADLINE_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf(
                    'Monotonic WireDeadlineBudget (%dms) is below minimum %dms in AgentRunLoopService (S03).',
                    $remainingMs,
                    self::MIN_WIRE_DEADLINE_MS,
                ),
                httpStatusOverride: 504,
            );
        }
    }
}
