<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Services;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Application\Contracts\CheckoutOrderRepository;
use FlexCrm\Modules\Billing\Application\Contracts\CheckoutPaymentProvider;
use FlexCrm\Modules\Billing\Domain\Problems\BillingProblems;
use FlexCrm\Modules\Billing\Domain\ValueObjects\CheckoutOrder;
use FlexCrm\Modules\Billing\Domain\ValueObjects\CheckoutPaymentIntent;
use FlexCrm\Modules\Provisioning\Contracts\AccountReservations;
use Psr\Clock\ClockInterface;

final readonly class CheckoutOrders
{
    public function __construct(
        private StorefrontPricing $pricing,
        private CheckoutOrderRepository $orders,
        private AccountReservations $accounts,
        private CheckoutPaymentProvider $payments,
        private ClockInterface $clock,
        private string $environment,
    ) {}

    /** @param list<array<string,mixed>> $lines */
    public function place(string $owner, string $key, array $lines, string $cycle): CheckoutOrder
    {
        if (!preg_match('/\A[a-zA-Z0-9._:-]{8,128}\z/', $key)) {
            throw new DomainProblem(ProblemCategory::Validation, 'billing.invalid_idempotency_key',
                'Provide an Idempotency-Key between 8 and 128 characters.');
        }
        $inputHash = hash('sha256', (new JcsCanonicalizer())->canonicalizeValue([$cycle, $lines], zeroFloat: true));

        return $this->orders->place($owner, $key, $inputHash, function () use ($owner, $lines, $cycle): CheckoutOrder {
            $quote = $this->pricing->preview($lines, $cycle);
            if (!$quote['published']) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'billing.catalog_not_published',
                    'Checkout requires a published catalog.');
            }
            $quote['environment'] = $this->environment;
            $quote['seller_ref'] = 'flexcrm';
            $id = UuidV7::generate();
            foreach ($quote['lines'] as $index => $line) {
                $reservation = $this->accounts->reserve($id, UuidV7::generate(), $owner);
                $quote['lines'][$index] = $line + [
                    'order_line_id' => $reservation->orderLineId,
                    'account_id' => $reservation->accountId,
                ];
            }
            $expires = $this->clock->now()->modify('+'.HamiltonTariffPriceCalculator::QUOTE_LOCK_TTL_SECONDS.' seconds');

            return new CheckoutOrder($id, $owner, $quote, $expires);
        });
    }

    /** @return array{operation_id: string, checkout_url: string} */
    public function pay(string $owner, string $id, string $hash): array
    {
        if (!$this->payments->isConfigured()) {
            $this->orders->get($owner, $id)->assertPayable($hash, $this->clock->now());
            throw BillingProblems::paymentProviderUnconfigured();
        }
        $candidate = UuidV7::generate();
        $order = $this->orders->accept($owner, $id, $hash, $candidate);
        $intent = CheckoutPaymentIntent::fromOrder($order);
        if ($intent->environment !== $this->environment) {
            throw new DomainProblem(ProblemCategory::Conflict, 'billing.order_environment_changed',
                'The order belongs to a different billing environment.');
        }

        // Only the transaction that stored this operation may start a new payment.
        $url = $intent->operationId === $candidate
            ? $this->payments->start($intent)
            : $this->payments->lookup($intent->operationId);
        if ($url === null) {
            throw new DomainProblem(ProblemCategory::Conflict, 'billing.order_in_progress',
                'The provider has not confirmed the operation yet.', retryable: true, retryAfterSeconds: 5);
        }

        return ['operation_id' => $intent->operationId, 'checkout_url' => $url];
    }
}
