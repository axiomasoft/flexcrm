<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Payment;

use FlexCrm\Modules\Billing\Application\Contracts\CheckoutPaymentProvider;
use FlexCrm\Modules\Billing\Domain\Problems\BillingProblems;
use FlexCrm\Modules\Billing\Domain\ValueObjects\CheckoutPaymentIntent;

final class UnconfiguredCheckoutProvider implements CheckoutPaymentProvider
{
    public function isConfigured(): bool
    {
        return false;
    }

    public function start(CheckoutPaymentIntent $accepted): never
    {
        throw BillingProblems::paymentProviderUnconfigured();
    }

    public function lookup(string $operationId): never
    {
        throw BillingProblems::paymentProviderUnconfigured();
    }

    public function cancel(string $operationId): never
    {
        throw BillingProblems::paymentProviderUnconfigured();
    }

    public function refund(string $operationId, string $refundId, int $amountMinor): never
    {
        throw BillingProblems::paymentProviderUnconfigured();
    }
}
