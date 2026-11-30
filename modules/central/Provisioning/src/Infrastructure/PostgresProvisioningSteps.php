<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use FlexCrm\Modules\Provisioning\Application\Actions\ActivateAccountAction;
use FlexCrm\Modules\Provisioning\Application\Actions\CompensateProvisioningSagaAction;
use FlexCrm\Modules\Provisioning\Application\Actions\ExecuteTenantBuildStepAction;
use FlexCrm\Modules\Provisioning\Application\Actions\ReserveAccountQuotaAction;
use FlexCrm\Modules\Provisioning\Application\Actions\SelectClusterPlacementAction;
use FlexCrm\Modules\Provisioning\Application\Ports\ClusterPlacementRepositoryPort;
use FlexCrm\Modules\Provisioning\Application\Ports\ProvisioningSteps;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;

final readonly class PostgresProvisioningSteps implements ProvisioningSteps
{
    public function __construct(
        private ClusterPlacementRepositoryPort $placements,
        private ReserveAccountQuotaAction $reserveAction,
        private SelectClusterPlacementAction $selectClusterAction,
        private ExecuteTenantBuildStepAction $buildStepAction,
        private ActivateAccountAction $activateAction,
        private CompensateProvisioningSagaAction $compensateAction,
    ) {}

    public function renew(ProvisioningSaga $saga): void
    {
        $this->placements->renewLease($saga);
    }

    public function reserve(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        return $this->reserveAction->execute($saga, $command);
    }

    public function selectCluster(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        return $this->selectClusterAction->execute($saga, $command);
    }

    public function startCloning(ProvisioningSaga $saga): bool
    {
        return $this->placements->advanceSaga($saga, SagaState::DbCloning, ['attempt_count' => 1]);
    }

    public function buildStep(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        return $this->buildStepAction->execute($saga, $command);
    }

    public function activate(ProvisioningSaga $saga): bool
    {
        return $this->activateAction->execute($saga);
    }

    public function cleanup(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        return $this->compensateAction->execute($saga, $command);
    }
}
