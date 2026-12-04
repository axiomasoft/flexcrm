<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Commerz;

use Axiomasoft\Commerz\Contracts\CommerzException;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzSubscriptionGateway;
use Throwable;

/**
 * ACL Adapter 5/5 encapsulating `axiomasoft/commerz` B2B customer subscription mutations.
 */
final readonly class CommerzSubscriptionAdapter implements CommerzSubscriptionGateway
{
    public function __construct(
        private ?object $commerzSubscriptionDriver = null,
    ) {}

    public function updateSubscription(
        string $companyId,
        string $subscriptionId,
        string $operation,
        ?string $planCode = null,
        ?string $billingCycle = null,
    ): array {
        try {
            if ($this->commerzSubscriptionDriver !== null && method_exists($this->commerzSubscriptionDriver, 'updateSubscription')) {
                /** @var array<string, mixed> $raw */
                $raw = $this->commerzSubscriptionDriver->updateSubscription(
                    $companyId,
                    $subscriptionId,
                    $operation,
                    $planCode,
                    $billingCycle,
                );

                return [
                    'subscription_id' => (string) ($raw['subscription_id'] ?? $subscriptionId),
                    'commerz_subscription_ref' => (string) ($raw['commerz_subscription_ref'] ?? 'sub:'.$subscriptionId),
                    'status' => (string) ($raw['status'] ?? 'active'),
                    'plan_code' => (string) ($raw['plan_code'] ?? ($planCode ?? 'b2b_pro')),
                    'billing_cycle' => (string) ($raw['billing_cycle'] ?? ($billingCycle ?? 'monthly')),
                    'amount_minor' => ZeroFloatAssertion::parseMinorUnitsInt($raw['amount_minor'] ?? 0),
                    'currency' => strtoupper((string) ($raw['currency'] ?? 'RUB')),
                    'next_billing_date' => (string) ($raw['next_billing_date'] ?? gmdate('Y-m-d')),
                ];
            }

            $status = match ($operation) {
                'pause' => 'paused',
                'cancel' => 'cancelled',
                default => 'active',
            };

            return [
                'subscription_id' => $subscriptionId,
                'commerz_subscription_ref' => 'sub:'.$subscriptionId,
                'status' => $status,
                'plan_code' => $planCode ?? 'b2b_pro',
                'billing_cycle' => $billingCycle ?? 'monthly',
                'amount_minor' => 0,
                'currency' => 'RUB',
                'next_billing_date' => gmdate('Y-m-d'),
            ];
        } catch (CommerzException|Throwable $error) {
            throw CommerzCatalogAdapter::mapCommerzFailure($error);
        }
    }
}
