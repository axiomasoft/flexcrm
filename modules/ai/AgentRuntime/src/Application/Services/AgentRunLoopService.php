<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Domain\TaintLevel;
use FlexCrm\Modules\AgentRuntime\Infrastructure\MarkdownExfiltrationSanitizer;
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
     * @param ?Closure(string, string, string, TaintLevel, string, string): array{
     *          phase: string,
     *          run_taint: TaintLevel,
     *          wrapped_content: string,
     *          delimiter_hmac: string
     *        } $contextSpotlighter
     * @param ?Closure(string, string, string, string, array<string, mixed>, string): array<string, mixed> $quarantinedIngressExtractor
     * @param ?Closure(string): array{sanitized: string, removed_count: int, blocked_urls: list<string>} $markdownOutputSanitizer
     * @param ?Closure(list<array<string, mixed>>): array{blocks: list<array<string, mixed>>, removed_count: int, blocked_urls: list<string>} $chatomAstBlockSanitizer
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
        private ?Closure $contextSpotlighter = null,
        private ?Closure $quarantinedIngressExtractor = null,
        private ?Closure $markdownOutputSanitizer = null,
        private TaintPolicyEvaluator $taintPolicyEvaluator = new TaintPolicyEvaluator(),
        private ?Closure $chatomAstBlockSanitizer = null,
        private ?Closure $runChannelVerifier = null,
    ) {}

    /**
     * Fail-closed E10.3 factory binding `ContextSpotlighter` (`Phase::ContextData`),
     * `QuarantinedIngressExtractor` (`tools = []`), and `MarkdownExfiltrationSanitizer` with zero silent fallbacks (`S11`).
     *
     * @param Closure(string, string): array{tenant_killed: bool, run_killed: bool} $killSwitchReader
     * @param Closure(array<string, mixed>, int, list<array<string, mixed>>, int, int): array<string, mixed> $modelTurnInvoker
     * @param Closure(array<string, mixed>, string, array<string, mixed>, int, int, ?string, bool): array<string, mixed> $inProcessToolExecutor
     * @param Closure(string, string, string, array<string, mixed>): void $runStepPersister
     * @param Closure(string, string, string, string, int, ?string): void $runStatusUpdater
     * @param Closure(array<string, mixed>, string, string, string, list<array<string, mixed>>, int, int): array<string, mixed> $chatomBlockDeliverer
     * @param Closure(): int $monotonicClockNs
     * @param Closure(string, string, string, TaintLevel, string, string): array{
     *          phase: string,
     *          run_taint: TaintLevel,
     *          wrapped_content: string,
     *          delimiter_hmac: string
     *        } $contextSpotlighter
     * @param Closure(string, string, string, string, array<string, mixed>, string): array<string, mixed> $quarantinedIngressExtractor
     * @param Closure(string): array{sanitized: string, removed_count: int, blocked_urls: list<string>} $markdownOutputSanitizer
     * @param ?Closure(list<array<string, mixed>>): array{blocks: list<array<string, mixed>>, removed_count: int, blocked_urls: list<string>} $chatomAstBlockSanitizer
     */
    #[\NoDiscard]
    public static function createWithTaintDefense(
        Closure $killSwitchReader,
        Closure $modelTurnInvoker,
        Closure $inProcessToolExecutor,
        Closure $runStepPersister,
        Closure $runStatusUpdater,
        Closure $chatomBlockDeliverer,
        Closure $monotonicClockNs,
        Closure $contextSpotlighter,
        Closure $quarantinedIngressExtractor,
        Closure $markdownOutputSanitizer,
        ?JcsCanonicalizer $jcs = null,
        ?TaintPolicyEvaluator $taintPolicyEvaluator = null,
        ?Closure $chatomAstBlockSanitizer = null,
        ?Closure $runChannelVerifier = null,
    ): self {
        $defaultAstSanitizer = static fn (array $blocks): array => (new MarkdownExfiltrationSanitizer())->sanitizeChatomAstBlocks($blocks);

        return new self(
            killSwitchReader: $killSwitchReader,
            modelTurnInvoker: $modelTurnInvoker,
            inProcessToolExecutor: $inProcessToolExecutor,
            runStepPersister: $runStepPersister,
            runStatusUpdater: $runStatusUpdater,
            chatomBlockDeliverer: $chatomBlockDeliverer,
            monotonicClockNs: $monotonicClockNs,
            jcs: $jcs ?? new JcsCanonicalizer(),
            contextSpotlighter: $contextSpotlighter,
            quarantinedIngressExtractor: $quarantinedIngressExtractor,
            markdownOutputSanitizer: $markdownOutputSanitizer,
            taintPolicyEvaluator: $taintPolicyEvaluator ?? new TaintPolicyEvaluator(),
            chatomAstBlockSanitizer: $chatomAstBlockSanitizer ?? $defaultAstSanitizer,
            runChannelVerifier: $runChannelVerifier,
        );
    }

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
     *   run_taint_level: string,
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
        $threadId = is_string($runContext['channel_id'] ?? null) && $runContext['channel_id'] !== ''
            ? $runContext['channel_id']
            : (is_string($runContext['thread_id'] ?? null) && $runContext['thread_id'] !== '' ? $runContext['thread_id'] : null);
        $messageId = is_string($runContext['message_id'] ?? null) && $runContext['message_id'] !== ''
            ? $runContext['message_id']
            : $runId;

        if ($accountId === '' || $companyId === '' || $runId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_run_context',
                detail: 'AgentRunLoopService requires non-empty account_id, company_id, and run_id.',
                httpStatusOverride: 422,
            );
        }

        // Initialize monotonic 5-level Taint Lattice for this run (`ADR-N32`)
        $runTaint = is_string($runContext['run_taint_level'] ?? null) && $runContext['run_taint_level'] !== ''
            ? TaintLevel::fromCanonical($runContext['run_taint_level'])
            : TaintLevel::TrustedActor;

        /** @var list<array<string, mixed>> $transcript */
        $transcript = is_array($runContext['initial_messages'] ?? null) ? array_values($runContext['initial_messages']) : [];

        // Spotlighting (`Phase::ContextData`) for untrusted context sources (KnowKit, Vaulter, CRM, Messenger, email)
        if (isset($runContext['context_sources']) && is_array($runContext['context_sources']) && $runContext['context_sources'] !== []) {
            if ($this->contextSpotlighter === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'ai.context_spotlighter_unavailable',
                    detail: 'ContextSpotlighter is required whenever context_sources are supplied to AgentRunLoopService.',
                    httpStatusOverride: 503,
                );
            }

            foreach ($runContext['context_sources'] as $source) {
                if (! is_array($source)) {
                    continue;
                }
                $sourceKind = is_string($source['source_kind'] ?? null) ? $source['source_kind'] : 'external_text';
                $rawContent = is_string($source['content'] ?? null) ? $source['content'] : '';
                $spotlighted = ($this->contextSpotlighter)(
                    $accountId,
                    $companyId,
                    $runId,
                    $runTaint,
                    $sourceKind,
                    $rawContent,
                );
                $runTaint = $runTaint->join($spotlighted['run_taint']);
                $transcript[] = [
                    'role' => 'context_data',
                    'phase' => $spotlighted['phase'],
                    'source_kind' => $sourceKind,
                    'delimiter_hmac' => $spotlighted['delimiter_hmac'],
                    'content' => $spotlighted['wrapped_content'],
                ];
            }
        }

        // Quarantined LLM extraction (`tools = []`, strict enum/integer schema) for raw external emails/leads
        if (isset($runContext['quarantined_ingress']) && is_array($runContext['quarantined_ingress'])) {
            if ($this->quarantinedIngressExtractor === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'ai.quarantined_extractor_unavailable',
                    detail: 'QuarantinedIngressExtractor is required whenever quarantined_ingress is supplied.',
                    httpStatusOverride: 503,
                );
            }

            $ingress = $runContext['quarantined_ingress'];
            $rawIngress = is_string($ingress['raw_content'] ?? null) ? $ingress['raw_content'] : '';
            /** @var array<string, mixed> $ingressSchema */
            $ingressSchema = is_array($ingress['schema'] ?? null) ? $ingress['schema'] : [];
            $ingressSource = is_string($ingress['source_kind'] ?? null) ? $ingress['source_kind'] : 'external_email';

            $extracted = ($this->quarantinedIngressExtractor)(
                $accountId,
                $companyId,
                $runId,
                $rawIngress,
                $ingressSchema,
                $ingressSource,
            );
            $runTaint = $runTaint->join(TaintLevel::InternalStructured);
            $runContext['extracted_ingress'] = $extracted['data'] ?? $extracted;
            $transcript[] = [
                'role' => 'quarantined_extraction',
                'phase' => $extracted['phase'] ?? 'context_data',
                'data' => $runContext['extracted_ingress'],
            ];
        }

        $runContext['run_taint_level'] = $runTaint->value;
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
                    'run_taint_level' => $runTaint->value,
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
                    'run_taint_level' => $runTaint->value,
                    'terminal_code' => $terminal,
                    'final_text' => null,
                    'pending_gate' => null,
                    'delivered_blocks' => null,
                ];
            }

            $runContext['run_taint_level'] = $runTaint->value;
            $turn = ($this->modelTurnInvoker)($runContext, $step, $transcript, $deadlineMonotonicNs, $nowNs);
            $stepsExecuted = $step;
            $turnType = (string) ($turn['type'] ?? 'final');

            ($this->runStepPersister)($accountId, $companyId, $runId, [
                'step_number' => $step,
                'step_kind' => $turnType === 'tool_call' ? 'tool_call' : 'final',
                'tool_name' => is_string($turn['tool_name'] ?? null) ? $turn['tool_name'] : null,
                'dispatch_id' => is_string($turn['dispatch_id'] ?? null) ? $turn['dispatch_id'] : null,
                'status' => 'recorded',
                'run_taint_level' => $runTaint->value,
                'payload_sha256' => hash('sha256', $this->jcs->canonicalizeValue($turn, zeroFloat: true)),
            ]);

            if ($turnType === 'final') {
                $finalText = is_string($turn['text'] ?? null) ? $turn['text'] : '';
                if ($this->markdownOutputSanitizer !== null && $finalText !== '') {
                    $sanitizedOutput = ($this->markdownOutputSanitizer)($finalText);
                    $finalText = $sanitizedOutput['sanitized'];
                }

                $deliveredBlocks = null;
                if (isset($turn['ast_blocks']) && is_array($turn['ast_blocks']) && $turn['ast_blocks'] !== []) {
                    /** @var list<array<string, mixed>> $blocks */
                    $blocks = array_values($turn['ast_blocks']);
                    $sanitizedAst = $this->chatomAstBlockSanitizer !== null
                        ? ($this->chatomAstBlockSanitizer)($blocks)
                        : (new MarkdownExfiltrationSanitizer())->sanitizeChatomAstBlocks($blocks);
                    $blocks = $sanitizedAst['blocks'];
                    if ($blocks !== []) {
                        $verifiedChannelId = $this->assertConfirmedChannelBinding($runContext, $accountId, $companyId, $runId, $threadId);
                        $deliveredBlocks = ($this->chatomBlockDeliverer)(
                            $runContext,
                            $runId,
                            $verifiedChannelId,
                            $messageId,
                            $blocks,
                            $deadlineMonotonicNs,
                            ($this->monotonicClockNs)(),
                        );
                    }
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
                    'run_taint_level' => $runTaint->value,
                    'terminal_code' => 'completed',
                    'final_text' => $finalText,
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
                $runContext['run_taint_level'] = $runTaint->value;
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
                        'run_taint_level' => $runTaint->value,
                        'terminal_code' => null,
                        'final_text' => null,
                        'pending_gate' => $pendingGate,
                        'delivered_blocks' => null,
                    ];
                }

                // Monotonically elevate taint when tool output introduces untrusted internal/external text
                if (is_string($toolResult['taint_level'] ?? null) && $toolResult['taint_level'] !== '') {
                    $runTaint = $runTaint->join(TaintLevel::fromCanonical($toolResult['taint_level']));
                }
                if (is_string($toolResult['taint_source'] ?? null) && $toolResult['taint_source'] !== '') {
                    $runTaint = $runTaint->join($this->taintPolicyEvaluator->resolveSourceTaint($toolResult['taint_source']));
                }

                $singleCanonicalText = ! array_key_exists('structuredContent', $toolResult)
                    && is_array($toolResult['content'] ?? null)
                    && array_is_list($toolResult['content'])
                    && count($toolResult['content']) === 1
                    && is_array($toolResult['content'][0] ?? null)
                    && ($toolResult['content'][0]['type'] ?? null) === 'text'
                    && is_string($toolResult['content'][0]['text'] ?? null)
                        ? $toolResult['content'][0]['text']
                        : null;
                $structuredResult = $singleCanonicalText ?? ($toolResult['structuredContent'] ?? $toolResult);
                if (is_string($toolResult['untrusted_content'] ?? null) && $this->contextSpotlighter !== null) {
                    $sourceKind = is_string($toolResult['taint_source'] ?? null)
                        ? $toolResult['taint_source']
                        : 'external_text';
                    $spotlightedTool = ($this->contextSpotlighter)(
                        $accountId,
                        $companyId,
                        $runId,
                        $runTaint,
                        $sourceKind,
                        $toolResult['untrusted_content'],
                    );
                    $runTaint = $runTaint->join($spotlightedTool['run_taint']);
                    $structuredResult = [
                        'phase' => $spotlightedTool['phase'],
                        'delimiter_hmac' => $spotlightedTool['delimiter_hmac'],
                        'content' => $spotlightedTool['wrapped_content'],
                    ];
                }

                $runContext['run_taint_level'] = $runTaint->value;
                $transcript[] = [
                    'role' => 'tool',
                    'tool_name' => $toolName,
                    'run_taint_level' => $runTaint->value,
                    'result' => $structuredResult,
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
            'run_taint_level' => $runTaint->value,
            'terminal_code' => 'max_steps_exceeded',
            'final_text' => null,
            'pending_gate' => null,
            'delivered_blocks' => null,
        ];
    }

    private function assertConfirmedChannelBinding(
        array $runContext,
        string $accountId,
        string $companyId,
        string $runId,
        ?string $channelId,
    ): string {
        if ($channelId === null || $channelId === '' || $channelId === $runId
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $channelId) !== 1
            || (array_key_exists('channel_binding_verified', $runContext) && $runContext['channel_binding_verified'] !== true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.unverified_run_channel_binding',
                detail: 'Structured block delivery requires a confirmed run-to-channel binding.',
                httpStatusOverride: 403,
            );
        }

        if ($this->runChannelVerifier === null || ($this->runChannelVerifier)($accountId, $companyId, $runId, $channelId) !== true) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.unverified_run_channel_binding',
                detail: 'The agent run is not bound to the target Messenger channel.',
                httpStatusOverride: 403,
            );
        }

        return $channelId;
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
