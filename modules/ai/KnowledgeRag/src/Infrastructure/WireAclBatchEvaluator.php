<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Zero-Lag Batch Wire ACL evaluator (`files.acl.evaluate_batch` & `entities.resolve_access_batch`).
 *
 * - Strictly enforces `transactionLevel() === 0` (`S04`) before any Wire RPC.
 * - Strictly enforces monotonic `WireDeadlineBudget >= 201ms` (`S03`).
 * - Evaluates at most 40 SQL pre-filtered candidates per batch (`0 ms` revocation lag).
 * - Fails closed on any unavailable authority or missing decision (silent exclusion).
 */
final readonly class WireAclBatchEvaluator
{
    public const int MAX_BATCH_SIZE = 40;
    public const int MIN_WIRE_DEADLINE_MS = Operation::MIN_TIMEOUT_MS; // 201ms

    public const string FILES_ACL_OPERATION = 'files.acl.evaluate_batch';
    public const string FILES_ACL_PATH = '/internal/v1/files/acl/evaluate-batch';

    public const string ENTITIES_ACL_OPERATION = 'entities.resolve_access_batch';
    public const string ENTITIES_ACL_PATH = '/internal/v1/entities/authority/resolve-access-batch';

    /**
     * @param Closure(string, string, array<string, mixed>, int, OperationContext): array<string, mixed> $wireRpcInvoker
     *        `(string $operationId, string $path, array $payload, int $timeoutMs, OperationContext $ctx): array`
     * @param Closure(): int $transactionLevelProbe
     * @param Closure(): int $monotonicClockNs
     */
    public function __construct(
        private Closure $wireRpcInvoker,
        private Closure $transactionLevelProbe,
        private Closure $monotonicClockNs,
    ) {}

    /**
     * Evaluates live ACL decisions for up to 40 candidates outside PG transactions.
     *
     * @param list<array<string, mixed>> $candidates
     * @return array<string, bool> Map of `chunk_id => bool` (`true` only when explicitly granted)
     */
    #[\NoDiscard]
    public function evaluate(OperationContext $ctx, array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }

        if (count($candidates) > self::MAX_BATCH_SIZE) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'knowledge.acl_batch_limit_exceeded',
                detail: sprintf('Wire ACL batch supports at most %d candidates per request.', self::MAX_BATCH_SIZE),
                httpStatusOverride: 422,
            );
        }

        $txLevel = ($this->transactionLevelProbe)();
        if ($txLevel !== 0) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'knowledge.transaction_active_during_wire_acl',
                detail: sprintf('S04 violation: Wire ACL RPC requires Tx0 (current transactionLevel=%d).', $txLevel),
                retryable: true,
                httpStatusOverride: 503,
            );
        }

        $decisions = [];
        $fileGroups = [];
        $entityGroups = [];

        foreach ($candidates as $candidate) {
            $chunkId = (string) ($candidate['chunk_id'] ?? '');
            if ($chunkId === '') {
                continue;
            }
            $decisions[$chunkId] = false;

            $sourceSystem = (string) ($candidate['source_system'] ?? '');
            $entityId = (string) ($candidate['source_entity_id'] ?? '');
            $entityType = (string) ($candidate['source_entity_type'] ?? 'document');
            if ($entityId === '') {
                continue;
            }

            if ($sourceSystem === 'vaulter' || $sourceSystem === 'files') {
                $fileGroups[$entityId][] = $chunkId;
            } else {
                $entityGroups[] = [
                    'chunk_id' => $chunkId,
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                ];
            }
        }

        if ($fileGroups !== []) {
            $budgetMs = $this->assertWireDeadline($ctx);
            $response = ($this->wireRpcInvoker)(
                self::FILES_ACL_OPERATION,
                self::FILES_ACL_PATH,
                [
                    'ability' => 'view',
                    'node_ids' => array_values(array_map('strval', array_keys($fileGroups))),
                ],
                $budgetMs,
                $ctx,
            );

            $allowedIds = $response['allowed_ids'] ?? null;
            if (is_array($allowedIds)) {
                $allowedLookup = array_fill_keys(array_map('strtolower', array_filter($allowedIds, 'is_string')), true);
                foreach ($fileGroups as $nodeId => $chunkIds) {
                    $granted = isset($allowedLookup[strtolower((string) $nodeId)]);
                    foreach ($chunkIds as $chunkId) {
                        $decisions[$chunkId] = $granted;
                    }
                }
            }
        }

        if ($entityGroups !== []) {
            $budgetMs = $this->assertWireDeadline($ctx);
            $items = [];
            $chunkByRef = [];
            foreach ($entityGroups as $idx => $entry) {
                $ref = 'item_'.$idx;
                $chunkByRef[$ref] = $entry['chunk_id'];
                $items[] = [
                    'ref_id' => $ref,
                    'entity_type' => $entry['entity_type'],
                    'entity_id' => $entry['entity_id'],
                ];
            }

            $response = ($this->wireRpcInvoker)(
                self::ENTITIES_ACL_OPERATION,
                self::ENTITIES_ACL_PATH,
                [
                    'purpose' => 'rag_grounding',
                    'items' => $items,
                ],
                $budgetMs,
                $ctx,
            );

            $results = $response['results'] ?? $response['decisions'] ?? null;
            if (is_array($results)) {
                foreach ($results as $key => $decision) {
                    if (! is_array($decision)) {
                        continue;
                    }
                    $ref = is_string($decision['ref_id'] ?? null) ? $decision['ref_id'] : (is_string($key) ? $key : null);
                    if ($ref === null || ! isset($chunkByRef[$ref])) {
                        continue;
                    }
                    $allowed = ($decision['allowed'] ?? $decision['visible'] ?? false) === true;
                    $decisions[$chunkByRef[$ref]] = $allowed;
                }
            }
        }

        return $decisions;
    }

    private function assertWireDeadline(OperationContext $ctx): int
    {
        $nowNs = ($this->monotonicClockNs)();
        $remainingMs = $ctx->remainingBudgetMs($nowNs);
        if ($remainingMs < self::MIN_WIRE_DEADLINE_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf(
                    'Monotonic WireDeadlineBudget (%dms) is below minimum %dms for Zero-Lag Wire ACL (S03).',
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
