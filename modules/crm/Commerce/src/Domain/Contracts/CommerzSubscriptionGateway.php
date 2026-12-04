<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Contracts;

/**
 * ACL Contract 5/5 isolating `axiomasoft/commerz` B2B customer subscriptions.
 */
interface CommerzSubscriptionGateway
{
    /**
     * @return array{
     *     subscription_id: string,
     *     commerz_subscription_ref: string,
     *     status: string,
     *     plan_code: string,
     *     billing_cycle: string,
     *     amount_minor: int,
     *     currency: string,
     *     next_billing_date: string,
     * }
     */
    public function updateSubscription(
        string $companyId,
        string $subscriptionId,
        string $operation,
        ?string $planCode = null,
        ?string $billingCycle = null,
    ): array;
}
