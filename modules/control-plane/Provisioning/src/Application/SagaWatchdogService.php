<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application;

use DateTimeImmutable;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use Psr\Log\LoggerInterface;
use Throwable;

interface SagaLeaseStore
{
    public function claim(?string $id): ?ProvisioningSaga;

    public function refresh(string $id): ?ProvisioningSaga;

    public function alert(ProvisioningSaga $saga): void;

    public function defer(string $id, string $lease): void;

    public function release(string $id, string $lease): void;
}

final readonly class SagaWatchdogService
{
    public function __construct(
        private SagaLeaseStore $leases,
        private SagaStepExecutor $executor,
        private LoggerInterface $log,
    ) {}

    public function tick(int $limit = 16, ?string $id = null): int
    {
        $processed = 0;
        while ($processed < $limit && ($saga = $this->leases->claim($id)) !== null) {
            $this->resume($saga);
            $processed++;
        }

        return $processed;
    }

    private function resume(ProvisioningSaga $saga): void
    {
        $lease = $saga->leaseOwner;
        $id = $saga->id;
        if ($lease === null) {
            return;
        }
        try {
            if (!$saga->alerted && (new DateTimeImmutable($saga->createdAt))->getTimestamp() < time() - 3600) {
                $this->log->critical('Provisioning saga is over one hour old.', ['saga_id' => $id, 'priority' => 'P1']);
                $this->leases->alert($saga);
            }
            do {
                $next = $this->executor->step($saga);
                $updated = $this->leases->refresh($id);
                if ($updated === null || ($updated->leaseOwner !== $lease && $next)) {
                    return;
                }
                $saga = $updated;
            } while ($next);
            if ($saga->state === SagaState::FailedCompensated) {
                $this->log->error('Account provisioning was compensated.', ['saga_id' => $id, 'error_code' => $saga->lastErrorCode]);
            }
        } catch (Throwable $failure) {
            $this->leases->defer($id, $lease);
            $this->log->warning('Provisioning saga was deferred.', [
                'saga_id' => $id, 'state' => $saga->state->value, 'error_class' => $failure::class,
            ]);
        } finally {
            $this->leases->release($id, $lease);
        }
    }
}
