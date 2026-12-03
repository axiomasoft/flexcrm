<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Actions;

use FlexCrm\Modules\Provisioning\Application\Ports\ClusterPlacementRepository;
use FlexCrm\Modules\Provisioning\Application\Ports\TenantDatabaseProvisioner;
use FlexCrm\Modules\Provisioning\Contracts\EntitlementSeeder;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use RuntimeException;

final readonly class CompensateProvisioningSagaAction
{
    public function __construct(
        private ClusterPlacementRepository $placements,
        private TenantDatabaseProvisioner $provisioner,
        private EntitlementSeeder $entitlements,
    ) {}

    public function __invoke(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        return $this->execute($saga, $command);
    }

    public function execute(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        $resource = $this->placements->findResource($saga);
        $account = $this->placements->assertDropFence($saga, $resource);
        $payload = $saga->payload;

        if ($resource !== null) {
            $this->placements->verifiedRecoveryGeneration($resource->recovery_generation);
            $this->provisioner->dropUnactivatedDatabase(
                $account,
                $resource,
                $saga,
                $payload,
                function (array $updated) use ($saga, $resource): void {
                    $this->placements->beginPhysicalDrop($saga, $resource, $updated);
                },
                function () use ($saga, $resource): void {
                    $this->placements->assertDropFence($saga, $resource, requireDeleting: true);
                },
            );
        }

        if ($saga->state === SagaState::RetryCleanup) {
            if ($resource === null) {
                throw new RuntimeException('Original provisioning claim disappeared during retry cleanup.');
            }
            foreach (['backend', 'database_oid', 'template_marker', 'seed_started', 'primary_company_id'] as $key) {
                unset($payload[$key]);
            }
            $this->placements->completeRetryCleanup($saga, $resource, $payload);

            return false;
        }

        $this->entitlements->release($command->operationId, $saga->accountId);
        unset($payload['backend']);
        $this->placements->completeCompensation($saga, $resource, $payload);

        return false;
    }
}
