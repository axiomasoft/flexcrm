<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Presentation;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Application\Services\AgentRunLoopService;
use FlexCrm\Modules\AgentRuntime\Domain\TransactionBoundaryViolationException;
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Fast-path (< 15 ms) asynchronous AgentRuntime entrypoint (`POST /v1/runs`):
 * 1. Validates 5D `FlexMcpScopeContext` in `Tx0` (rejecting wildcards & boundary overrides).
 * 2. Registers run in `ai_agt` in a short transaction (zero LLM/tool work inside HTTP request).
 * 3. Enqueues turn job onto Redis queue `ai-agent-turns` outside DB transactions (`S04`).
 * 4. Returns `202 Accepted` with `run_id` and signed Laravel Reverb channel token `{accountId}`.
 */
final readonly class AgentRunsController
{
    public const string AGENT_TURNS_QUEUE = 'ai-agent-turns';

    /** @var list<string> */
    private const array READONLY_TARIFF_STATUSES = [
        'suspended_readonly',
        'blocked_over_quota',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_BODY_BOUNDARY_KEYS = [
        'tenantid',
        'accountid',
        'companyid',
        'activecompanyid',
        'actorid',
        'activeroleid',
        'hostscopehash',
        'scope',
        'grants',
    ];

    /**
     * @param Closure(array<string, string|list<string>|null>): array{
     *   account_id: string,
     *   company_id: string,
     *   actor_id: string,
     *   active_role_id: string,
     *   host_scope_hash: string,
     *   active_role_capabilities: list<string>,
     *   account_tariff_slots: list<string>,
     *   account_tariff_features: list<string>,
     *   account_tariff_status?: string
     * } $scopeAuthenticator
     * @param Closure(array<string, mixed>): void $runRegistrar
     * @param Closure(string, array<string, mixed>): void $queueEnqueuer `(string $queueName, array $jobPayload): void`
     * @param Closure(string, string, string): string $reverbTokenSigner `(string $accountId, string $runId, string $channel): string`
     * @param Closure(): int $transactionLevelProbe
     */
    public function __construct(
        private Closure $scopeAuthenticator,
        private Closure $runRegistrar,
        private Closure $queueEnqueuer,
        private Closure $reverbTokenSigner,
        private Closure $transactionLevelProbe,
    ) {}

    public function create(Request $request): Response
    {
        return $this->handleCreateRaw(
            headers: $request->headers->all(),
            rawBody: (string) $request->getContent(),
        );
    }

    /**
     * @param array<string, string|list<string>|null> $headers
     */
    #[\NoDiscard]
    public function handleCreateRaw(array $headers, string $rawBody): Response
    {
        try {
            $txBefore = ($this->transactionLevelProbe)();
            if ($txBefore !== 0) {
                throw new TransactionBoundaryViolationException('tenant', $txBefore);
            }

            // 1. Validate 5D FlexMcpScopeContext strictly in Tx0
            $scope = ($this->scopeAuthenticator)($headers);
            $this->assertScopeValid($scope);

            // 2. S02 Duplicate JSON key & zero-float validation + S11 boundary-free body check
            $decoded = $this->decodeStrictBody($rawBody);
            $this->assertNoBoundaryFields($decoded);

            $prompt = $decoded['prompt'] ?? null;
            if (! is_string($prompt) || trim($prompt, " \n\r\t\v") === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'ai.run_prompt_required',
                    detail: 'Non-empty string "prompt" is required to start an AgentRuntime run.',
                    httpStatusOverride: 422,
                );
            }

            $maxSteps = isset($decoded['max_steps']) && is_int($decoded['max_steps'])
                ? $decoded['max_steps']
                : AgentRunLoopService::MAX_STEPS_PER_RUN;
            if ($maxSteps < 1 || $maxSteps > AgentRunLoopService::MAX_STEPS_PER_RUN) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'ai.invalid_max_steps',
                    detail: sprintf('max_steps must be within [1..%d].', AgentRunLoopService::MAX_STEPS_PER_RUN),
                    httpStatusOverride: 422,
                );
            }

            $runId = UuidV7::generate();
            $accountId = $scope['account_id'];
            $companyId = $scope['company_id'];
            $cleanPrompt = trim($prompt, " \n\r\t\v");
            $threadId = is_string($decoded['thread_id'] ?? null) && $decoded['thread_id'] !== ''
                ? $decoded['thread_id']
                : $runId;
            $reverbChannel = sprintf('private-ai.runs.%s.%s', $accountId, $runId);

            // 3. Register run in ai_agt in a short TX
            ($this->runRegistrar)([
                'run_id' => $runId,
                'account_id' => $accountId,
                'company_id' => $companyId,
                'actor_id' => $scope['actor_id'],
                'active_role_id' => $scope['active_role_id'],
                'host_scope_hash' => $scope['host_scope_hash'],
                'thread_id' => $threadId,
                'prompt' => $cleanPrompt,
                'max_steps' => $maxSteps,
                'status' => 'accepted',
                'reverb_channel' => $reverbChannel,
            ]);

            // S04: Ensure registrar committed its short TX before enqueueing to Redis
            $txAfterRegister = ($this->transactionLevelProbe)();
            if ($txAfterRegister !== 0) {
                throw new TransactionBoundaryViolationException('tenant', $txAfterRegister);
            }

            // 4. Enqueue lightweight turn onto Redis queue `ai-agent-turns` (no heavy work in HTTP worker)
            ($this->queueEnqueuer)(self::AGENT_TURNS_QUEUE, [
                'run_id' => $runId,
                'account_id' => $accountId,
                'company_id' => $companyId,
                'actor_id' => $scope['actor_id'],
                'active_role_id' => $scope['active_role_id'],
                'host_scope_hash' => $scope['host_scope_hash'],
                'thread_id' => $threadId,
                'prompt' => $cleanPrompt,
                'max_steps' => $maxSteps,
            ]);

            // 5. Mint signed Laravel Reverb channel token bound to `{accountId}`
            $reverbToken = ($this->reverbTokenSigner)($accountId, $runId, $reverbChannel);
            if ($reverbToken === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Internal,
                    errorCode: 'ai.reverb_token_sign_failed',
                    detail: 'Failed to sign Laravel Reverb channel token.',
                    httpStatusOverride: 500,
                );
            }

            $responseBody = [
                'run_id' => $runId,
                'status' => 'accepted',
                'queue' => self::AGENT_TURNS_QUEUE,
                'max_steps' => $maxSteps,
                'reverb_channel' => $reverbChannel,
                'reverb_token' => $reverbToken,
            ];

            return new Response(
                content: json_encode($responseBody, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                status: 202,
                headers: [
                    'Cache-Control' => 'no-store',
                    'Content-Type' => 'application/json',
                ],
            );
        } catch (DomainProblem $problem) {
            return $this->problemResponse($problem);
        } catch (TransactionBoundaryViolationException $exception) {
            return $this->problemResponse(new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: $exception->errorCode,
                detail: $exception->getMessage(),
                httpStatusOverride: $exception->httpStatus,
                previous: $exception,
            ));
        } catch (Throwable) {
            return $this->problemResponse(new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.runs_service_unavailable',
                detail: 'AgentRuntime runs endpoint encountered an unexpected error.',
                httpStatusOverride: 503,
            ));
        }
    }

    /**
     * @param array{
     *   account_id: string,
     *   company_id: string,
     *   actor_id: string,
     *   active_role_id: string,
     *   host_scope_hash: string,
     *   active_role_capabilities: list<string>,
     *   account_tariff_slots: list<string>,
     *   account_tariff_features: list<string>,
     *   account_tariff_status?: string
     * } $scope
     */
    private function assertScopeValid(array $scope): void
    {
        if ($scope['account_id'] === '' || $scope['company_id'] === '' || $scope['actor_id'] === ''
            || $scope['active_role_id'] === '' || $scope['host_scope_hash'] === ''
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'ai.scope_context_incomplete',
                detail: 'Verified 5D FlexMcpScopeContext is incomplete.',
                httpStatusOverride: 401,
            );
        }

        $tariffStatus = $scope['account_tariff_status'] ?? 'active';
        if (in_array($tariffStatus, self::READONLY_TARIFF_STATUSES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.tariff_readonly',
                detail: sprintf('Account tariff status "%s" blocks creating new AgentRuntime runs.', $tariffStatus),
                httpStatusOverride: 403,
            );
        }

        if (! in_array('plan:base', $scope['account_tariff_slots'], true)
            || ! in_array('ai.agents.enabled', $scope['account_tariff_features'], true)
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.tariff_required',
                detail: 'Account tariff lacks active plan:base / ai.agents.enabled entitlement.',
                httpStatusOverride: 403,
            );
        }

        if ($scope['active_role_capabilities'] === []) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.permission_denied',
                detail: 'Active role lacks any granted capabilities to start an AgentRuntime run.',
                httpStatusOverride: 403,
            );
        }

        foreach ($scope['active_role_capabilities'] as $cap) {
            if ($cap === '' || str_contains($cap, '*')) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'ai.wildcard_capability_forbidden',
                    detail: sprintf('S11 Violation: wildcard capability "%s" is strictly forbidden.', $cap),
                    httpStatusOverride: 403,
                );
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeStrictBody(string $rawBody): array
    {
        try {
            $_ = StreamingJsonLexer::scan($rawBody, zeroFloat: true);
            $decoded = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.duplicate_json_key',
                detail: 'S02 Violation: duplicate JSON key rejected on POST /v1/runs.',
                httpStatusOverride: 400,
                previous: $exception,
            );
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.run_payload_invalid',
                detail: 'Invalid JSON request body on POST /v1/runs: '.$exception->getMessage(),
                httpStatusOverride: 400,
                previous: $exception,
            );
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.run_payload_invalid',
                detail: 'POST /v1/runs body must be a JSON object.',
                httpStatusOverride: 400,
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertNoBoundaryFields(array $payload): void
    {
        foreach ($payload as $key => $value) {
            $normalized = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $key));
            if (in_array($normalized, self::FORBIDDEN_BODY_BOUNDARY_KEYS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'ai.boundary_argument_forbidden',
                    detail: sprintf('S11 Violation: boundary field "%s" is forbidden in POST /v1/runs body.', $key),
                    httpStatusOverride: 422,
                );
            }
            if (is_array($value)) {
                /** @var array<string, mixed> $nested */
                $nested = $value;
                $this->assertNoBoundaryFields($nested);
            }
        }
    }

    private function problemResponse(DomainProblem $problem): Response
    {
        $status = $problem->httpStatus();
        $body = [
            'type' => $problem->problemType('urn:flexcrm:error:'),
            'title' => $problem->category->value,
            'status' => $status,
            'code' => $problem->errorCode,
            'error_code' => $problem->errorCode,
            'detail' => $problem->getMessage(),
            'context' => $problem->context,
        ];

        return new Response(
            content: json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            status: $status,
            headers: [
                'Cache-Control' => 'no-store',
                'Content-Type' => 'application/problem+json',
            ],
        );
    }
}
