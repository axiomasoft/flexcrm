<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Contracts;

use FlexCrm\Modules\Billing\Domain\ValueObjects\CheckoutPaymentIntent;

/** Provider calls run after commit. Start must deduplicate on the stored operation ID. */
interface CheckoutPaymentProvider
{
    public function isConfigured(): bool;

    public function start(CheckoutPaymentIntent $accepted): string;

    /** Returns the existing checkout URL, or null until the provider confirms the operation. */
    public function lookup(string $operationId): ?string;

    public function cancel(string $operationId): void;

    public function refund(string $operationId, string $refundId, int $amountMinor): void;
}
