<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Contracts;

/** Reads the durable settlement for a specific server-priced order line inside the control-plane transaction. */
interface ProvisioningPayment
{
    /** No external I/O. Confirm the full amount, currency, payer, account and command hash, including the granted plan. */
    #[\NoDiscard]
    public function confirmed(string $accountId, string $signupKey, string $inputHash): bool;
}
