<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Presentation;

use Closure;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Application\Services\StrictHitlGateAuthorizer;
use FlexCrm\Modules\AgentRuntime\Domain\TransactionBoundaryViolationException;
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Unified Phase 2 HITL REST controller (`CF-19`, `ADR-N31`):
 * - `POST /v1/confirmations/{gateId}/approve`
 * - `POST /v1/confirmations/{gateId}/reject`
 *
 * Authenticates approver strictly from verified request identity proof (`S11`),
 * rejects duplicate JSON keys and floats before decoding (`S02`), and strips/rejects
 * any boundary override keys in the JSON body.
 */
final readonly class ConfirmationApprovalController
{
    public const int DEFAULT_DEADLINE_MS = 5_000;

    /** @var list<string> */
    private const array FORBIDDEN_BODY_BOUNDARY_KEYS = [
        'tenantid',
        'accountid',
        'companyid',
        'activecompanyid',
        'actorid',
        'approveractorid',
        'activeroleid',
        'approverroleid',
        'hostscopehash',
    ];

    /**
     * @param Closure(array<string, string|list<string>|null>): array{
     *   account_id: string,
     *   company_id: string,
     *   approver_actor_id: string,
     *   approver_active_role_id: string,
     *   deadline_remaining_ms?: int
     * } $approverAuthenticator
     */
    public function __construct(
        private StrictHitlGateAuthorizer $authorizer,
        private Closure $approverAuthenticator,
    ) {}

    public function approve(Request $request, string $gateId): Response
    {
        return $this->handleApproveRaw(
            gateId: $gateId,
            headers: $request->headers->all(),
            rawBody: (string) $request->getContent(),
            startedMonotonicNs: (int) hrtime(true),
        );
    }

    public function reject(Request $request, string $gateId): Response
    {
        return $this->handleRejectRaw(
            gateId: $gateId,
            headers: $request->headers->all(),
            rawBody: (string) $request->getContent(),
            startedMonotonicNs: (int) hrtime(true),
        );
    }

    /**
     * @param array<string, string|list<string>|null> $headers
     */
    #[\NoDiscard]
    public function handleApproveRaw(
        string $gateId,
        array $headers,
        string $rawBody,
        ?int $startedMonotonicNs = null,
    ): Response {
        $nowNs = $startedMonotonicNs ?? (int) hrtime(true);

        try {
            $identity = ($this->approverAuthenticator)($headers);
            $decoded = $this->decodeStrictBody($rawBody);
            $this->assertNoBoundaryFields($decoded);

            $submittedHash = $decoded['submitted_payload_jcs_hash']
                ?? $decoded['payload_jcs_hash']
                ?? null;
            if (! is_string($submittedHash) || $submittedHash === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'ai.confirmation_payload_hash_required',
                    detail: 'submitted_payload_jcs_hash (at1:<sha256>) is required to approve ConfirmationGate.',
                    httpStatusOverride: 422,
                );
            }

            $taintAck = ($decoded['explicit_taint_ack'] ?? $decoded['explicit_taint_warning_acknowledged'] ?? false) === true;
            $deadlineMs = isset($identity['deadline_remaining_ms'])
                ? $identity['deadline_remaining_ms']
                : self::DEFAULT_DEADLINE_MS;
            $deadlineNs = $nowNs + ($deadlineMs * 1_000_000);

            $result = $this->authorizer->authorizeAndCommit(
                accountId: $identity['account_id'],
                companyId: $identity['company_id'],
                gateId: $gateId,
                approverActorId: $identity['approver_actor_id'],
                approverActiveRoleId: $identity['approver_active_role_id'],
                submittedPayloadJcsHash: $submittedHash,
                explicitTaintWarningAcknowledged: $taintAck,
                deadlineMonotonicNs: $deadlineNs,
                nowMonotonicNs: $nowNs,
                rawSubmittedBody: $rawBody,
            );

            return new Response(
                content: json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                status: 200,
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
                errorCode: 'ai.confirmation_service_unavailable',
                detail: 'ConfirmationGate approval endpoint encountered an unexpected error.',
                httpStatusOverride: 503,
            ));
        }
    }

    /**
     * @param array<string, string|list<string>|null> $headers
     */
    #[\NoDiscard]
    public function handleRejectRaw(
        string $gateId,
        array $headers,
        string $rawBody,
        ?int $startedMonotonicNs = null,
    ): Response {
        $_ = $startedMonotonicNs;

        try {
            $identity = ($this->approverAuthenticator)($headers);
            $decoded = trim($rawBody, " \n\r\t\v") === '' ? [] : $this->decodeStrictBody($rawBody);
            $this->assertNoBoundaryFields($decoded);

            $reason = is_string($decoded['reason'] ?? null) ? $decoded['reason'] : 'rejected_by_human';

            $result = $this->authorizer->reject(
                accountId: $identity['account_id'],
                companyId: $identity['company_id'],
                gateId: $gateId,
                approverActorId: $identity['approver_actor_id'],
                approverActiveRoleId: $identity['approver_active_role_id'],
                reason: $reason,
            );

            return new Response(
                content: json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                status: 200,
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
                errorCode: 'ai.confirmation_service_unavailable',
                detail: 'ConfirmationGate rejection endpoint encountered an unexpected error.',
                httpStatusOverride: 503,
            ));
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
                detail: 'S02 Violation: duplicate JSON key rejected in confirmation request body.',
                httpStatusOverride: 400,
                previous: $exception,
            );
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.confirmation_payload_invalid',
                detail: 'Invalid confirmation JSON body: '.$exception->getMessage(),
                httpStatusOverride: 400,
                previous: $exception,
            );
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.confirmation_payload_invalid',
                detail: 'Confirmation request body must be a JSON object.',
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
                    detail: sprintf('S11 Violation: boundary field "%s" is forbidden in confirmation request body.', $key),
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
