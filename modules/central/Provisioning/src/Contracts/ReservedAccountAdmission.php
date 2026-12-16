<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Contracts;

/** Internal entry point for the order worker after payment confirmation. */
interface ReservedAccountAdmission
{
    #[\NoDiscard]
    public function admitReserved(ReservedAccount $reserved, ProvisionAccountCommand $command, string $traceparent): ProvisionedAccountReceipt;
}
