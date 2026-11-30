<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Actions;

use FlexCrm\Modules\Provisioning\Application\Ports\ClusterPlacementRepositoryPort;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;

final readonly class SelectClusterPlacementAction
{
    public function __construct(private ClusterPlacementRepositoryPort $placements) {}

    public function __invoke(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        return $this->execute($saga, $command);
    }

    public function execute(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        $generation = $this->placements->verifiedRecoveryGeneration();
        $preferred = $this->placements->preferredClusterId($command->account->region_cell_hint ?? null);
        $databaseName = $this->placements->databaseNameFor($saga, $command);

        return $this->placements->claimClusterCapacity($saga, $command, $generation, $preferred, $databaseName);
    }
}
