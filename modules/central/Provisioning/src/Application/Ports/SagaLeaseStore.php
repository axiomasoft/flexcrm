<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Ports;

use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;

interface SagaLeaseStore
{
    public function claim(?string $id): ?ProvisioningSaga;

    public function refresh(string $id): ?ProvisioningSaga;

    public function alert(ProvisioningSaga $saga): void;

    public function defer(string $id, string $lease): void;

    public function release(string $id, string $lease): void;
}
