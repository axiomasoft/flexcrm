<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Actions;

use FlexCrm\Modules\Provisioning\Application\Ports\ClusterPlacementRepositoryPort;
use FlexCrm\Modules\Provisioning\Application\Ports\TenantDatabaseProvisionerPort;
use FlexCrm\Modules\Provisioning\Contracts\ProvisioningProblem;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use RuntimeException;

final readonly class ActivateAccountAction
{
    public function __construct(
        private ClusterPlacementRepositoryPort $placements,
        private TenantDatabaseProvisionerPort $provisioner,
    ) {}

    public function __invoke(ProvisioningSaga $saga): bool
    {
        return $this->execute($saga);
    }

    public function execute(ProvisioningSaga $saga): bool
    {
        $resource = $this->placements->findResource($saga) ?? throw new RuntimeException('Provisioning claim disappeared.');
        $this->placements->verifiedRecoveryGeneration($resource->recovery_generation);
        $this->provisioner->assertPhysicalClusterMatches($resource->cluster_id, $saga);

        try {
            return $this->placements->activateAccount(
                $saga,
                $resource,
                $this->placements->routeRef($resource->cluster_id, 'direct'),
                $this->placements->routeRef($resource->cluster_id, 'pooler'),
            );
        } catch (RuntimeException $failure) {
            // An uncertain commit can only transition if the old VERIFIED state and lease still exist.
            if ($saga->state === SagaState::Activated || $this->placements->inOpenTransaction()) {
                throw $failure;
            }

            return $this->placements->advanceSaga($saga, $saga->cleanupState(), [
                'last_error_code' => $failure instanceof ProvisioningProblem ? $failure->errorCode : 'account_activation_failed',
            ]);
        }
    }
}
