<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application;

use FlexCrm\Modules\Provisioning\Application\Ports\ProvisionAccountStore;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionedAccountReceipt;

final readonly class ProvisionAccountHandler
{
    public function __construct(private ProvisionAccountStore $store) {}

    public function admit(ProvisionAccountCommand $command, string $traceparent): ProvisionedAccountReceipt
    {
        return $this->store->admit($command, $traceparent);
    }

    public function status(string $id): ProvisionedAccountReceipt
    {
        return $this->store->status($id);
    }
}
