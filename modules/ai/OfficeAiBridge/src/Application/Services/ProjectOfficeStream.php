<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Application\Services;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Application\Services\StreamingPiiDemasker;
use FlexCrm\Modules\OfficeAiBridge\Domain\Contracts\RealtimeBroker;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Outbox-cursor-backed Office AI stream projector combining `StreamingPiiDemasker`
 * with `RealtimeBroker` (Redis Streams wakeup -> Laravel Reverb `:8081`, zero PG listen-notify).
 *
 * Enforces `Tx0` (`S04`) and monotonic `WireDeadlineBudget >= 201ms` (`S03`) before claiming
 * and on each projection loop iteration, retaining unacked outbox intents on failure (`S06`).
 */
final readonly class ProjectOfficeStream
{
    public const int MIN_WIRE_DEADLINE_MS = Operation::MIN_TIMEOUT_MS; // 201ms

    /**
     * @param Closure(string, string, int, int): list<array{
     *   cursor_seq: int,
     *   event_type: string,
     *   chunk_text?: string,
     *   payload?: array<string, mixed>,
     *   is_final?: bool
     * }> $outboxIntentLoader
     *        Loads unprojected outbox intents `(string $companyId, string $sessionId, int $afterCursorSeq, int $limit)`.
     * @param Closure(string, string, int, string): void $outboxCursorCommitter
     *        Atomically marks outbox intent projected with fenced cursor `(string $companyId, string $sessionId, int $cursorSeq, string $streamId)`.
     * @param Closure(string, string, string, ?string): ?string $piiTokenResolver
     *        Resolves `(string $category, string $tokenShortId, ?string $inflection): ?string` for `StreamingPiiDemasker`.
     * @param Closure(): int $transactionLevelProbe
     * @param Closure(): int $monotonicClockNs
     */
    public function __construct(
        private RealtimeBroker $broker,
        private Closure $outboxIntentLoader,
        private Closure $outboxCursorCommitter,
        private Closure $piiTokenResolver,
        private Closure $transactionLevelProbe,
        private Closure $monotonicClockNs,
    ) {}

    /**
     * Projects outbox intents since `$afterCursorSeq`, demasking split `[[PII:...]]` tokens cleanly across chunks.
     *
     * @return array{
     *   projected_count: int,
     *   last_cursor_seq: int,
     *   deferred_deadline_count: int,
     *   stream_ids: list<string>
     * }
     */
    #[\NoDiscard]
    public function projectSinceCursor(
        OperationContext $ctx,
        string $sessionId,
        int $afterCursorSeq = 0,
        int $limit = 100,
    ): array {
        $txLevel = ($this->transactionLevelProbe)();
        if ($txLevel !== 0) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'office_ai.transaction_active_during_projection',
                detail: sprintf('S04 violation: ProjectOfficeStream requires Tx0 (transactionLevel=%d).', $txLevel),
                retryable: true,
                httpStatusOverride: 503,
            );
        }

        $companyId = $ctx->activeCompanyId?->value;
        if ($companyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'office_ai.company_scope_required',
                detail: 'Active company scope is required to project Office stream.',
                httpStatusOverride: 403,
            );
        }

        // S03: Check monotonic deadline BEFORE scanning outbox intents
        $this->assertDeadlineBudget($ctx);

        $intents = ($this->outboxIntentLoader)($companyId, $sessionId, max(0, $afterCursorSeq), max(1, min(200, $limit)));
        $demasker = new StreamingPiiDemasker($this->piiTokenResolver);

        $projectedCount = 0;
        $deferredCount = 0;
        $lastCursor = $afterCursorSeq;
        $streamIds = [];

        foreach ($intents as $intent) {
            $nowNs = ($this->monotonicClockNs)();
            if ($ctx->remainingBudgetMs($nowNs) < self::MIN_WIRE_DEADLINE_MS) {
                ++$deferredCount;

                continue;
            }

            $cursorSeq = $intent['cursor_seq'];
            $eventType = $intent['event_type'];
            $payload = $intent['payload'] ?? [];

            if (is_string($intent['chunk_text'] ?? null)) {
                $demasked = $demasker->push($intent['chunk_text']);
                if (($intent['is_final'] ?? false) === true) {
                    $demasked .= $demasker->finish();
                }
                $payload['text'] = $demasked;
            } elseif (($intent['is_final'] ?? false) === true) {
                $tail = $demasker->finish();
                if ($tail !== '') {
                    $payload['tail_text'] = $tail;
                }
            }

            $published = $this->broker->publish(
                accountId: $ctx->accountId->value,
                sessionId: $sessionId,
                eventType: $eventType,
                payload: $payload + ['cursor_seq' => $cursorSeq],
                cursorId: (string) $cursorSeq,
            );

            ($this->outboxCursorCommitter)($companyId, $sessionId, $cursorSeq, $published['stream_id']);
            ++$projectedCount;
            $lastCursor = max($lastCursor, $cursorSeq);
            $streamIds[] = $published['stream_id'];
        }

        return [
            'projected_count' => $projectedCount,
            'last_cursor_seq' => $lastCursor,
            'deferred_deadline_count' => $deferredCount,
            'stream_ids' => $streamIds,
        ];
    }

    /**
     * Recovers missed frames from durable Redis Stream since `$afterStreamCursor`.
     *
     * @return list<array{cursor: string, event_type: string, payload: array<string, mixed>}>
     */
    #[\NoDiscard]
    public function recoverStream(OperationContext $ctx, string $sessionId, string $afterStreamCursor = '0-0', int $limit = 100): array
    {
        return $this->broker->readSinceCursor($ctx->accountId->value, $sessionId, $afterStreamCursor, $limit);
    }

    private function assertDeadlineBudget(OperationContext $ctx): void
    {
        $remainingMs = $ctx->remainingBudgetMs(($this->monotonicClockNs)());
        if ($remainingMs < self::MIN_WIRE_DEADLINE_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf(
                    'Monotonic WireDeadlineBudget (%dms) is below minimum %dms for ProjectOfficeStream (S03).',
                    $remainingMs,
                    self::MIN_WIRE_DEADLINE_MS,
                ),
                retryable: true,
                httpStatusOverride: 504,
            );
        }
    }
}
