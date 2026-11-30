<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Ports;

use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionedAccountReceipt;

interface ProvisionAccountStore
{
    public function admit(ProvisionAccountCommand $command, string $traceparent): ProvisionedAccountReceipt;

    public function status(string $id): ProvisionedAccountReceipt;
}
