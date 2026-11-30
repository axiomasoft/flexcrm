<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application;

use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;

interface ProvisioningSteps
{
    public function renew(ProvisioningSaga $saga): void;

    public function reserve(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool;

    public function selectCluster(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool;

    public function startCloning(ProvisioningSaga $saga): bool;

    public function buildStep(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool;

    public function activate(ProvisioningSaga $saga): bool;

    public function cleanup(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool;
}

final readonly class SagaStepExecutor
{
    public function __construct(private ProvisioningSteps $steps) {}

    /** A false result yields until the next eligible watchdog tick. */
    public function step(ProvisioningSaga $saga): bool
    {
        if ($saga->state->terminal()) {
            return false;
        }
        $this->steps->renew($saga);
        $command = ProvisionAccountCommand::fromStored($saga->payload['command'], $saga->payload['input_hash']);

        return match ($saga->state) {
            SagaState::Received => $this->steps->reserve($saga, $command),
            SagaState::QuotaReserved => $this->steps->selectCluster($saga, $command),
            SagaState::ClusterSelected => $this->steps->startCloning($saga),
            SagaState::DbCloning, SagaState::PostCloneHardened, SagaState::Seeded => $this->steps->buildStep($saga, $command),
            SagaState::Verified, SagaState::Activated => $this->steps->activate($saga),
            SagaState::RetryCleanup, SagaState::Compensating => $this->steps->cleanup($saga, $command),
            SagaState::Completed, SagaState::FailedCompensated => false,
        };
    }
}
