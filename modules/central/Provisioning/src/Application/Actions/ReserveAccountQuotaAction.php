<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Actions;

use FlexCrm\Modules\Provisioning\Application\Ports\ClusterPlacementRepositoryPort;
use FlexCrm\Modules\Provisioning\Contracts\EntitlementSeedingPort;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Contracts\ProvisioningProblem;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;

final readonly class ReserveAccountQuotaAction
{
    public function __construct(
        private ClusterPlacementRepositoryPort $placements,
        private EntitlementSeedingPort $entitlements,
    ) {}

    public function __invoke(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        return $this->execute($saga, $command);
    }

    public function execute(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        // The durable RECEIVED row is the intent. Both reserve and release use its original operation ID.
        try {
            $this->entitlements->reserve($command, $saga->accountId);
        } catch (ProvisioningProblem $failure) {
            if ($failure->retryable || $failure->status >= 500) {
                throw $failure;
            }

            return $this->placements->advanceSaga($saga, SagaState::Compensating, [
                'last_error_code' => $failure->errorCode,
            ]);
        }

        return $this->placements->advanceSaga($saga, SagaState::QuotaReserved);
    }
}
