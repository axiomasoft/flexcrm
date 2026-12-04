<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Signed Wire RPC client for the 2 `apps/files` Vaulter AI document contracts (`CF-13`, `S04`/`S05`):
 * 1) `POST /internal/v1/files/documents/get-read-snapshot` (ACL + FLS + 4-vector `pv` + AEAD `read_token` TTL <= 900s + `knk_document_id`)
 * 2) `POST /internal/v1/files/documents/apply-proposal` (`expected_base_revision`, `at1:` idempotency, Yjs `strict_profile = true`, strictly `v_document_suggestions`).
 */
final readonly class VaulterAiWireClient
{
    public const int MIN_WIRE_DEADLINE_MS = Operation::MIN_TIMEOUT_MS; // 201ms
    public const int MAX_READ_TOKEN_TTL_SECONDS = 900;

    public const string GET_READ_SNAPSHOT_OPERATION = 'files.documents.get_read_snapshot';
    public const string GET_READ_SNAPSHOT_PATH = '/internal/v1/files/documents/get-read-snapshot';

    public const string APPLY_PROPOSAL_OPERATION = 'files.documents.apply_proposal';
    public const string APPLY_PROPOSAL_PATH = '/internal/v1/files/documents/apply-proposal';

    private const string AT1_PATTERN = '/\Aat1:[0-9a-f]{64}\z/';
    private const string DIGEST_PATTERN = '/\A[0-9a-f]{64}\z/';

    /**
     * @param Closure(string, string, array<string, mixed>, array<string, string>, int, OperationContext): array<string, mixed> $wireRpcTransport
     *        `(string $operation, string $path, array $payload, array $wireHeaders, int $timeoutMs, OperationContext $ctx): array`
     * @param Closure(): int $transactionLevelProbe
     * @param Closure(): int $monotonicClockNs
     */
    public function __construct(
        private Closure $wireRpcTransport,
        private Closure $transactionLevelProbe,
        private Closure $monotonicClockNs,
    ) {}

    /**
     * Calls `POST /internal/v1/files/documents/get-read-snapshot` outside DB transactions.
     *
     * @return array{
     *   excerpt: string,
     *   read_token: string,
     *   expires_at: string,
     *   ttl_seconds: int,
     *   pv: array<string, mixed>,
     *   knk_document_id: ?string
     * }
     */
    #[\NoDiscard]
    public function getReadSnapshot(
        OperationContext $ctx,
        string $nodeId,
        ?string $cursor = null,
        int $limit = 10,
    ): array {
        $this->assertTx0();
        $timeoutMs = $this->assertWireDeadline($ctx);

        $payload = [
            'node_id' => strtolower($nodeId),
            'limit' => max(1, min(20, $limit)),
        ];
        if ($cursor !== null && $cursor !== '') {
            $payload['cursor'] = $cursor;
        }

        $headers = [
            'FlexCrm-Traceparent' => $ctx->traceparent,
            'FlexCrm-Operation-Id' => $ctx->operationId->value,
        ];

        $response = ($this->wireRpcTransport)(
            self::GET_READ_SNAPSHOT_OPERATION,
            self::GET_READ_SNAPSHOT_PATH,
            $payload,
            $headers,
            $timeoutMs,
            $ctx,
        );

        $readToken = $response['read_token'] ?? null;
        $expiresAt = $response['expires_at'] ?? null;
        $ttlSeconds = (int) ($response['ttl_seconds'] ?? self::MAX_READ_TOKEN_TTL_SECONDS);

        if (! is_string($readToken) || $readToken === '' || ! is_string($expiresAt) || $expiresAt === ''
            || $ttlSeconds < 1 || $ttlSeconds > self::MAX_READ_TOKEN_TTL_SECONDS) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'office_ai.invalid_read_snapshot_response',
                detail: 'get-read-snapshot must return a valid AEAD read_token with TTL <= 900s.',
                httpStatusOverride: 503,
            );
        }

        $rawPv = $response['pv'] ?? null;
        if (! is_array($rawPv)) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'office_ai.missing_permission_vector',
                detail: 'get-read-snapshot must return the 4-vector pv ACL/FLS stamp.',
                httpStatusOverride: 503,
            );
        }

        /** @var array<string, mixed> $pv */
        $pv = [];
        foreach ($rawPv as $key => $value) {
            if (! is_string($key) || $key === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'office_ai.missing_permission_vector',
                    detail: 'get-read-snapshot pv stamp must use non-empty string keys.',
                    httpStatusOverride: 503,
                );
            }
            $pv[$key] = $value;
        }

        foreach (['read', 'comment', 'suggest', 'edit'] as $requiredFlag) {
            if (! array_key_exists($requiredFlag, $pv) || ! is_bool($pv[$requiredFlag])) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'office_ai.missing_permission_vector',
                    detail: 'get-read-snapshot must return all 4 boolean permission vector flags (read, comment, suggest, edit).',
                    httpStatusOverride: 503,
                );
            }
        }

        $knkDocId = $response['knk_document_id'] ?? null;

        return [
            'excerpt' => (string) ($response['excerpt'] ?? ''),
            'read_token' => $readToken,
            'expires_at' => $expiresAt,
            'ttl_seconds' => $ttlSeconds,
            'pv' => $pv,
            'knk_document_id' => is_string($knkDocId) && $knkDocId !== '' ? $knkDocId : null,
        ];
    }

    /**
     * Calls `POST /internal/v1/files/documents/apply-proposal` strictly into `v_document_suggestions`
     * with `strict_profile = true` and `at1:` idempotency (never mutating live `Y.Doc`).
     *
     * @param array<string, mixed> $yjsDelta
     * @return array{
     *   proposal_id: string,
     *   revision_id: string,
     *   target_table: string,
     *   strict_profile: bool,
     *   y_doc_mutated: bool
     * }
     */
    #[\NoDiscard]
    public function applyProposal(
        OperationContext $ctx,
        string $nodeId,
        string $proposalId,
        string $digest,
        int $expectedBaseRevision,
        string $idempotencyKeyAt1,
        string $readToken,
        array $yjsDelta,
    ): array {
        $this->assertTx0();
        $timeoutMs = $this->assertWireDeadline($ctx);

        if (preg_match(self::AT1_PATTERN, $idempotencyKeyAt1) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'office_ai.invalid_at1_idempotency_key',
                detail: 'apply-proposal requires a canonical at1:<sha256> idempotency key.',
                httpStatusOverride: 422,
            );
        }

        if (preg_match(self::DIGEST_PATTERN, $digest) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'office_ai.invalid_proposal_digest',
                detail: 'apply-proposal requires a valid SHA-256 proposal digest.',
                httpStatusOverride: 422,
            );
        }

        if ($expectedBaseRevision < 0 || $readToken === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'office_ai.invalid_proposal_preconditions',
                detail: 'apply-proposal requires expected_base_revision >= 0 and a non-empty AEAD read_token.',
                httpStatusOverride: 422,
            );
        }

        $payload = [
            'node_id' => strtolower($nodeId),
            'proposal_id' => strtolower($proposalId),
            'digest' => strtolower($digest),
            'expected_base_revision' => $expectedBaseRevision,
            'idempotency_key' => $idempotencyKeyAt1,
            'read_token' => $readToken,
            'strict_profile' => true,
            'target_table' => 'v_document_suggestions',
            'yjs_delta' => $yjsDelta,
        ];

        $headers = [
            'FlexCrm-Traceparent' => $ctx->traceparent,
            'FlexCrm-Operation-Id' => $ctx->operationId->value,
            'FlexCrm-Idempotency-Key' => $idempotencyKeyAt1,
        ];

        $response = ($this->wireRpcTransport)(
            self::APPLY_PROPOSAL_OPERATION,
            self::APPLY_PROPOSAL_PATH,
            $payload,
            $headers,
            $timeoutMs,
            $ctx,
        );

        $targetTable = $response['target_table'] ?? null;
        $yDocMutated = ($response['y_doc_mutated'] ?? false) === true;
        $strictProfile = $response['strict_profile'] ?? null;

        if ($targetTable !== 'v_document_suggestions' || $yDocMutated || $strictProfile !== true) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'office_ai.unsafe_proposal_target',
                detail: 'apply-proposal must write strictly to v_document_suggestions with strict_profile=true and zero direct Y.Doc mutation.',
                httpStatusOverride: 409,
            );
        }

        return [
            'proposal_id' => (string) ($response['proposal_id'] ?? $proposalId),
            'revision_id' => (string) ($response['revision_id'] ?? ''),
            'target_table' => $targetTable,
            'strict_profile' => $strictProfile,
            'y_doc_mutated' => false,
        ];
    }

    private function assertTx0(): void
    {
        $txLevel = ($this->transactionLevelProbe)();
        if ($txLevel !== 0) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'office_ai.transaction_active_during_wire_io',
                detail: sprintf('S04 violation: VaulterAiWireClient requires Tx0 (transactionLevel=%d).', $txLevel),
                retryable: true,
                httpStatusOverride: 503,
            );
        }
    }

    private function assertWireDeadline(OperationContext $ctx): int
    {
        $remainingMs = $ctx->remainingBudgetMs(($this->monotonicClockNs)());
        if ($remainingMs < self::MIN_WIRE_DEADLINE_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf(
                    'Monotonic WireDeadlineBudget (%dms) is below minimum %dms for Vaulter AI Wire call (S03).',
                    $remainingMs,
                    self::MIN_WIRE_DEADLINE_MS,
                ),
                retryable: true,
                httpStatusOverride: 504,
            );
        }

        return $remainingMs;
    }
}
