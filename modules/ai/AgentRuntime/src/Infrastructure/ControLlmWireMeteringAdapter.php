<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Domain\DispatchReplayDetectedException;
use FlexCrm\Modules\AgentRuntime\Domain\TransactionBoundaryViolationException;
use FlexCrm\Sdk\Attributes\Operation;

/**
 * Signed Wire RPC adapter for `flexcrm_control.ai_metering` (`apps/central`) used across
 * Steps 3, 4, 6-release, and 7-capture/overdraft of the `ControLLM` 7-step barrier (`S03`/`S04`/`S05`).
 */
final readonly class ControLlmWireMeteringAdapter
{
    public const int MIN_WIRE_DEADLINE_MS = Operation::MIN_TIMEOUT_MS; // 201ms

    public const string RESERVE_V2_ENDPOINT = '/internal/v1/ai-metering/reservations/reserve';
    public const string AUTHORIZE_DISPATCH_ENDPOINT = '/internal/v1/ai-metering/reservations/authorize-dispatch';
    public const string RELEASE_V2_ENDPOINT = '/internal/v1/ai-metering/reservations/release';
    public const string CAPTURE_V2_ENDPOINT = '/internal/v1/ai-metering/reservations/capture';
    public const string RECORD_OVERDRAFT_V2_ENDPOINT = '/internal/v1/ai-metering/reservations/record-overdraft';

    /**
     * @param Closure(string, string, array<string, mixed>, array<string, string>, int): array<string, mixed> $wireRpcTransport
     *        `(string $endpoint, string $operation, array $payload, array $wireHeaders, int $timeoutMs): array`
     * @param Closure(): int $transactionLevelProbe
     */
    public function __construct(
        private Closure $wireRpcTransport,
        private Closure $transactionLevelProbe,
    ) {}

    /**
     * Step 3: Wire RPC `POST /internal/v1/ai-metering/reservations/reserve` (`controllm.reserve_v2`).
     *
     * @param array<string, mixed> $scope
     * @param array<string, mixed> $clampedBounds
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function reserveV2(
        array $scope,
        string $dispatchId,
        string $attemptKey,
        array $clampedBounds,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): array {
        $this->assertTx0();
        $remainingMs = $this->assertDeadlineBudget($deadlineMonotonicNs, $nowMonotonicNs);

        $response = ($this->wireRpcTransport)(
            self::RESERVE_V2_ENDPOINT,
            'controllm.reserve_v2',
            [
                'dispatch_id' => $dispatchId,
                'attempt_key' => $attemptKey,
                'bounds' => $clampedBounds,
            ],
            $this->buildWireHeaders($scope, $attemptKey, $remainingMs),
            $remainingMs,
        );

        $reservationId = $response['reservation_id'] ?? null;
        if (! is_string($reservationId) || $reservationId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.metering_reserve_failed',
                detail: 'ControLLM reserve_v2 response did not return a valid reservation_id.',
                httpStatusOverride: 503,
            );
        }

        return $response;
    }

    /**
     * Step 4: Anti-replay `authorize_dispatch` verifying `$authResult->replayed === false`
     * (throws `DispatchReplayDetectedException` immediately when `replayed === true`).
     *
     * @param array<string, mixed> $scope
     * @return object{
     *   dispatchAuthorized: bool,
     *   replayed: bool,
     *   dispatchId: string,
     *   reservationId: string,
     *   externalEffectKey: string,
     *   dispatchFence: int
     * }
     */
    #[\NoDiscard]
    public function authorizeDispatch(
        array $scope,
        string $dispatchId,
        string $reservationId,
        string $attemptKey,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): object {
        $this->assertTx0();
        $remainingMs = $this->assertDeadlineBudget($deadlineMonotonicNs, $nowMonotonicNs);

        $response = ($this->wireRpcTransport)(
            self::AUTHORIZE_DISPATCH_ENDPOINT,
            'controllm.authorize_dispatch',
            [
                'dispatch_id' => $dispatchId,
                'reservation_id' => $reservationId,
                'attempt_key' => $attemptKey,
            ],
            $this->buildWireHeaders($scope, 'authorize:'.$dispatchId, $remainingMs),
            $remainingMs,
        );

        $replayed = $response['replayed'] ?? null;
        if ($replayed === true) {
            throw new DispatchReplayDetectedException($dispatchId, $reservationId);
        }
        if ($replayed !== false) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.metering_dispatch_proof_missing',
                detail: 'ControLLM authorize_dispatch omitted a boolean replay proof.',
                httpStatusOverride: 503,
            );
        }

        $authorized = ($response['dispatch_authorized'] ?? false) === true;
        if ($authorized !== true) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.metering_dispatch_denied',
                detail: sprintf('ControLLM authorize_dispatch denied dispatch "%s" for reservation "%s".', $dispatchId, $reservationId),
                httpStatusOverride: 402,
            );
        }

        $externalEffectKey = $response['external_effect_key'] ?? null;
        $dispatchFence = $response['dispatch_fence'] ?? null;
        if (! is_string($externalEffectKey) || preg_match('/\A[a-f0-9]{64}\z/', $externalEffectKey) !== 1
            || ! is_int($dispatchFence) || $dispatchFence < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.metering_dispatch_proof_missing',
                detail: 'ControLLM authorize_dispatch omitted the quota effect key or dispatch fence.',
                httpStatusOverride: 503,
            );
        }

        return (object) [
            'dispatchAuthorized' => true,
            'replayed' => false,
            'dispatchId' => $dispatchId,
            'reservationId' => $reservationId,
            'externalEffectKey' => $externalEffectKey,
            'dispatchFence' => $dispatchFence,
        ];
    }

    /**
     * Step 6 rollback: releases reservation strictly when `AgentHub` fails BEFORE generation starts.
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function releaseV2(
        array $scope,
        string $dispatchId,
        string $reservationId,
        string $attemptKey,
        string $reason,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): array {
        $this->assertTx0();
        $remainingMs = $this->assertDeadlineBudget($deadlineMonotonicNs, $nowMonotonicNs);

        return ($this->wireRpcTransport)(
            self::RELEASE_V2_ENDPOINT,
            'controllm.release_v2',
            [
                'dispatch_id' => $dispatchId,
                'reservation_id' => $reservationId,
                'attempt_key' => $attemptKey,
                'reason' => $reason,
            ],
            $this->buildWireHeaders($scope, 'release:'.$dispatchId, $remainingMs),
            $remainingMs,
        );
    }

    /**
     * Step 7 settlement: captures finalized usage against `flexcrm_control.ai_metering` AFTER `persistWithFsync()`.
     *
     * @param array<string, mixed> $scope
     * @param array<string, mixed> $receipt
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function captureV2(
        array $scope,
        string $dispatchId,
        string $reservationId,
        string $attemptKey,
        array $receipt,
        string $receiptSha256,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): array {
        $this->assertTx0();
        $remainingMs = $this->assertDeadlineBudget($deadlineMonotonicNs, $nowMonotonicNs);
        $this->assertValidReceiptDigest($receiptSha256);

        return ($this->wireRpcTransport)(
            self::CAPTURE_V2_ENDPOINT,
            'controllm.capture_v2',
            [
                'dispatch_id' => $dispatchId,
                'reservation_id' => $reservationId,
                'attempt_key' => $attemptKey,
                'receipt' => $receipt,
                'receipt_sha256' => $receiptSha256,
            ],
            $this->buildWireHeaders($scope, 'capture:'.$dispatchId, $remainingMs),
            $remainingMs,
        );
    }

    /**
     * Step 7 overdraft settlement: records actual usage exceeding clamped reservation AFTER `persistWithFsync()`.
     *
     * @param array<string, mixed> $scope
     * @param array<string, mixed> $receipt
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function recordOverdraftV2(
        array $scope,
        string $dispatchId,
        string $reservationId,
        string $attemptKey,
        array $receipt,
        string $receiptSha256,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): array {
        $this->assertTx0();
        $remainingMs = $this->assertDeadlineBudget($deadlineMonotonicNs, $nowMonotonicNs);
        $this->assertValidReceiptDigest($receiptSha256);

        return ($this->wireRpcTransport)(
            self::RECORD_OVERDRAFT_V2_ENDPOINT,
            'controllm.record_overdraft_v2',
            [
                'dispatch_id' => $dispatchId,
                'reservation_id' => $reservationId,
                'attempt_key' => $attemptKey,
                'receipt' => $receipt,
                'receipt_sha256' => $receiptSha256,
            ],
            $this->buildWireHeaders($scope, 'overdraft:'.$dispatchId, $remainingMs),
            $remainingMs,
        );
    }

    private function assertTx0(): void
    {
        $txLevel = ($this->transactionLevelProbe)();
        if ($txLevel !== 0) {
            throw new TransactionBoundaryViolationException('tenant', $txLevel);
        }
    }

    private function assertDeadlineBudget(int $deadlineMonotonicNs, int $nowMonotonicNs): int
    {
        $remainingNs = $deadlineMonotonicNs - $nowMonotonicNs;
        $remainingMs = $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
        if ($remainingMs < self::MIN_WIRE_DEADLINE_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf(
                    'Monotonic WireDeadlineBudget (%dms) is below minimum %dms for ControLLM metering call (S03).',
                    $remainingMs,
                    self::MIN_WIRE_DEADLINE_MS,
                ),
                httpStatusOverride: 504,
            );
        }

        return $remainingMs;
    }

    private function assertValidReceiptDigest(string $receiptSha256): void
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $receiptSha256) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.receipt_digest_invalid',
                detail: 'ControLLM settlement requires a 64-hex SHA-256 fsync receipt digest (S05).',
                httpStatusOverride: 422,
            );
        }
    }

    /**
     * @param array<string, mixed> $scope
     * @return array<string, string>
     */
    private function buildWireHeaders(array $scope, string $idempotencyKey, int $remainingMs): array
    {
        return [
            'FlexCrm-Account-Id' => (string) ($scope['account_id'] ?? ''),
            'FlexCrm-Company-Id' => (string) ($scope['company_id'] ?? ''),
            'FlexCrm-Actor-Id' => (string) ($scope['actor_id'] ?? ''),
            'FlexCrm-Active-Role-Id' => (string) ($scope['active_role_id'] ?? ''),
            'FlexCrm-Host-Scope-Hash' => (string) ($scope['host_scope_hash'] ?? ''),
            'FlexCrm-Caller-Cell' => 'ai',
            'FlexCrm-Idempotency-Key' => $idempotencyKey,
            'FlexCrm-Deadline-Remaining-Ms' => (string) $remainingMs,
        ];
    }
}
