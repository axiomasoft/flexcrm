<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Services;

use FlexCrm\Modules\Entitlements\Application\Actions\AcquireCapacityAction;
use FlexCrm\Modules\Entitlements\Application\Actions\AcquireSeatAction;
use FlexCrm\Modules\Entitlements\Application\Actions\RecordStorageGaugeAction;
use FlexCrm\Modules\Entitlements\Application\Actions\ReleaseCapacityAction;
use FlexCrm\Modules\Entitlements\Application\Actions\ReleaseSeatAction;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaCommandResult;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaWireCommand;
use FlexCrm\Modules\Entitlements\Domain\Problems\EntitlementsProblems;

final readonly class QuotaOperationService
{
    public function __construct(
        private AcquireSeatAction $acquireSeat,
        private ReleaseSeatAction $releaseSeat,
        private AcquireCapacityAction $acquireCapacity,
        private ReleaseCapacityAction $releaseCapacity,
        private RecordStorageGaugeAction $recordStorage,
    ) {}

    public function dispatch(QuotaWireCommand $command, DeadlineClock $deadline): QuotaCommandResult
    {
        if (($command->payload['account_id'] ?? null) !== $command->accountId) {
            throw EntitlementsProblems::invalidTenantBinding();
        }

        return match ($command->operationName) {
            'cp.quotas.acquire_seat' => $this->acquireSeat->execute($command, $deadline),
            'cp.quotas.release_seat' => $this->releaseSeat->execute($command, $deadline),
            'cp.quotas.acquire_capacity' => $this->acquireCapacity->execute($command, $deadline),
            'cp.quotas.release_capacity' => $this->releaseCapacity->execute($command, $deadline),
            'cp.entitlements.record_storage_sample' => $this->recordStorage->execute($command, $deadline),
            default => throw EntitlementsProblems::invalidRoute(),
        };
    }
}
