<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Services;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Domain\Contracts\TransactionBoundaryGuard;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupDispatcher;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupIntent;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupIntentHandler;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupTransport;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Universal platform WakeupEngine extracted from Tasks (`S04`, `CF-13`, `ADR-N29`).
 *
 * Completely decoupled from `Tasks` classes and tables; uses Redis Streams / Reverb / Outbox
 * via `WakeupTransport` with zero PG `LISTEN/NOTIFY` and strict `TransactionBoundaryGuard` enforcement.
 */
final readonly class WakeupEngineService implements WakeupDispatcher
{
    private const string SINK_NAME = 'wakeup_engine.transport';

    /**
     * @param TransactionBoundaryGuard|(Closure(string): void)|null $txGuard
     * @param iterable<WakeupIntentHandler> $handlers
     * @param (Closure(WakeupIntent, string, OperationContext): void)|null $deliverySink
     */
    public function __construct(
        private WakeupTransport $transport,
        private TransactionBoundaryGuard|Closure|null $txGuard = null,
        private iterable $handlers = [],
        private ?Closure $deliverySink = null,
    ) {}

    public function dispatch(
        WakeupIntent $intent,
        OperationContext $ctx,
    ): string {
        $this->guardOutsideTransaction();
        $companyId = $this->requireCompanyId($ctx);
        $dispatchId = UuidV7::generate();

        $this->transport->publish(
            intent: $intent,
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            dispatchId: $dispatchId,
        );

        return $dispatchId;
    }

    public function dispatchBatch(
        array $intents,
        OperationContext $ctx,
    ): array {
        $this->guardOutsideTransaction();
        $companyId = $this->requireCompanyId($ctx);

        $dispatchIds = [];
        foreach ($intents as $intent) {
            $dispatchId = UuidV7::generate();
            $this->transport->publish(
                intent: $intent,
                accountId: $ctx->accountId->value,
                companyId: $companyId,
                dispatchId: $dispatchId,
            );
            $dispatchIds[] = $dispatchId;
        }

        return $dispatchIds;
    }

    public function dispatchFromCursor(
        string $streamKey,
        ?string $cursor,
        int $batchSize,
        OperationContext $ctx,
    ): array {
        $this->guardOutsideTransaction();
        $companyId = $this->requireCompanyId($ctx);
        $clamped = max(1, min(100, $batchSize));

        $batch = $this->transport->readBatch($streamKey, $cursor, $clamped);
        $count = 0;

        foreach ($batch['items'] as $item) {
            if (strtolower($item['company_id']) !== strtolower($companyId)) {
                continue;
            }

            if ($this->deliverItem($item['intent'], $item['dispatch_id'], $ctx)) {
                ++$count;
            }
        }

        return [
            'dispatched' => $count,
            'next_cursor' => $batch['next_cursor'],
        ];
    }

    private function deliverItem(WakeupIntent $intent, string $dispatchId, OperationContext $ctx): bool
    {
        $delivered = false;

        foreach ($this->handlers as $handler) {
            if ($handler->supports($intent->wakeupType)) {
                $handler->handle($intent, $dispatchId, $ctx);
                $delivered = true;
            }
        }

        if ($this->deliverySink !== null) {
            ($this->deliverySink)($intent, $dispatchId, $ctx);
            $delivered = true;
        }

        return $delivered;
    }

    private function guardOutsideTransaction(): void
    {
        if ($this->txGuard instanceof TransactionBoundaryGuard) {
            $this->txGuard->assertOutsideTransaction(self::SINK_NAME);

            return;
        }

        if ($this->txGuard instanceof Closure) {
            ($this->txGuard)(self::SINK_NAME);
        }
    }

    private function requireCompanyId(OperationContext $ctx): string
    {
        if ($ctx->activeCompanyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'views.wakeup_company_required',
                detail: 'Wakeup dispatch requires an active company context.',
            );
        }

        return $ctx->activeCompanyId->value;
    }
}
