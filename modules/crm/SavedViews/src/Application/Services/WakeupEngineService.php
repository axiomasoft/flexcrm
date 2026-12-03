<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Services;

use Closure;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupDispatcher;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupTransport;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\WakeupIntent;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Universal platform WakeupEngine extracted from Tasks (`S04`, `CF-13`, `ADR-N29`).
 *
 * Completely decoupled from `Tasks` classes and tables; uses Redis Streams / Reverb / Outbox
 * via `WakeupTransport` with zero PG `LISTEN/NOTIFY` and strict `ExternalIoGuard` enforcement.
 */
final readonly class WakeupEngineService implements WakeupDispatcher
{
    private const string SINK_NAME = 'wakeup_engine.transport';

    /**
     * @param ConnectionInterface|(Closure(): ?ConnectionInterface)|null $dbConnectionGuard
     */
    public function __construct(
        private WakeupTransport $transport,
        private ConnectionInterface|Closure|null $dbConnectionGuard = null,
    ) {}

    public function dispatch(
        WakeupIntent $intent,
        OperationContext $ctx,
        ?ConnectionInterface $db = null,
    ): string {
        $this->guardOutsideTransaction($db);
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
        ?ConnectionInterface $db = null,
    ): array {
        $this->guardOutsideTransaction($db);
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
        ?ConnectionInterface $db = null,
    ): array {
        $this->guardOutsideTransaction($db);
        $companyId = $this->requireCompanyId($ctx);
        $clamped = max(1, min(100, $batchSize));

        $batch = $this->transport->readBatch($streamKey, $cursor, $clamped);
        $count = 0;

        foreach ($batch['items'] as $item) {
            if (strtolower($item['company_id']) !== strtolower($companyId)) {
                continue;
            }
            $this->transport->publish(
                intent: $item['intent'],
                accountId: $ctx->accountId->value,
                companyId: $companyId,
                dispatchId: $item['dispatch_id'],
            );
            ++$count;
        }

        return [
            'dispatched' => $count,
            'next_cursor' => $batch['next_cursor'],
        ];
    }

    private function guardOutsideTransaction(?ConnectionInterface $explicitDb): void
    {
        $conn = $explicitDb ?? $this->resolveGuardConnection();
        if ($conn instanceof ConnectionInterface) {
            ExternalIoGuard::assertOutsideTransaction($conn, self::SINK_NAME);
        }
    }

    private function resolveGuardConnection(): ?ConnectionInterface
    {
        if ($this->dbConnectionGuard instanceof Closure) {
            return ($this->dbConnectionGuard)();
        }

        return $this->dbConnectionGuard;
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
