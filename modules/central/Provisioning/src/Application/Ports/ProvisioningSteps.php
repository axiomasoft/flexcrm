<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Ports;

use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;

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
