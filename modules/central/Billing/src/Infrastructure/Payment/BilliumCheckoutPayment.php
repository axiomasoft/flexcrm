<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Payment;

use Billium\Laravel\MinorMoney;
use DateTimeZone;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Domain\ValueObjects\CheckoutPaymentIntent;
use InvalidArgumentException;

/** Builds a payment dispatch payload for Rust Billium. Only Billium confirms settlement. */
final readonly class BilliumCheckoutPayment
{
    public function __construct(
        private BillingScope $scope,
        private string $merchantAccountRef,
        private string $bindingRevision,
        private int $routingEpoch,
        private string $executionProfile,
    ) {}

    /** @return array<string, mixed> */
    #[\NoDiscard]
    public function prepare(CheckoutPaymentIntent $intent): array
    {
        if ($intent->sellerRef !== $this->scope->sellerRef || $intent->environment !== $this->scope->environment) {
            throw new InvalidArgumentException('Order and merchant scopes differ.');
        }

        $money = MinorMoney::of((string) $intent->total->toInt(), $intent->total->currency);

        return [
            'schema' => 'execution.payment.dispatch.v1',
            'commandKey' => $intent->operationId,
            'operationRef' => $intent->operationId,
            'operationKind' => 'charge',
            'installationRef' => $this->scope->installationRef,
            'sellerRef' => $intent->sellerRef,
            'environment' => $intent->environment,
            'source' => [
                'context' => $this->scope->intentOwnerNamespaces[0] ?? 'saas-billing',
                'intentRef' => $intent->operationId,
                'orderRef' => $intent->orderId,
            ],
            'executionProfile' => $this->executionProfile,
            'routingEpoch' => $this->routingEpoch,
            'merchantAccountRef' => $this->merchantAccountRef,
            'bindingRevision' => $this->bindingRevision,
            'requestedAt' => $intent->acceptedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'money' => $money->fields(),
        ];
    }

    /**
     * Correlation only. The requested amount is not proof of money received.
     *
     * @param array<string, mixed> $status
     */
    #[\NoDiscard]
    public function matchesOperation(CheckoutPaymentIntent $intent, array $status): bool
    {
        $command = $this->prepare($intent);
        $requested = $status['requested'] ?? null;

        return ($status['installationRef'] ?? null) === $command['installationRef']
            && ($status['environment'] ?? null) === $command['environment']
            && ($status['sellerRef'] ?? null) === $command['sellerRef']
            && ($status['merchantAccountRef'] ?? null) === $command['merchantAccountRef']
            && ($status['bindingRevision'] ?? null) === $command['bindingRevision']
            && ($status['operationRef'] ?? null) === $command['operationRef']
            && ($status['rootOperationRef'] ?? null) === $command['operationRef']
            && ($status['operationKind'] ?? null) === $command['operationKind']
            && is_array($requested)
            && ($requested['currency'] ?? null) === $command['money']['currency']
            && ($requested['minor'] ?? null) === $command['money']['minor'];
    }
}
