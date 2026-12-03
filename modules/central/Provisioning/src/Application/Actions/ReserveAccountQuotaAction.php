<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Provisioning\Application\Ports\ClusterPlacementRepository;
use FlexCrm\Modules\Provisioning\Contracts\EntitlementSeeder;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;

final readonly class ReserveAccountQuotaAction
{
    public function __construct(
        private ClusterPlacementRepository $placements,
        private EntitlementSeeder $entitlements,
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
        } catch (DomainProblem $failure) {
            if ($failure->isRetryable() || $failure->httpStatus() >= 500) {
                throw $failure;
            }

            return $this->placements->advanceSaga($saga, SagaState::Compensating, [
                'last_error_code' => $failure->legacyV1Code() ?? $failure->errorCode,
            ]);
        }

        return $this->placements->advanceSaga($saga, SagaState::QuotaReserved);
    }
}
