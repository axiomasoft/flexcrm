<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Payment;

use Billium\Contracts\Contracts\Codec;
use Billium\Contracts\Data\Currency;
use Billium\Contracts\Data\Envelopes\ExecutePayment;
use Billium\Contracts\Data\Envelopes\ExecutionStatus;
use Billium\Contracts\Data\Money;
use Billium\Execution\Data\ExecutionScope;
use DateTimeZone;
use FlexCrm\Modules\Billing\Domain\ValueObjects\CheckoutPaymentIntent;
use InvalidArgumentException;
use LogicException;

/** Builds a Billium command for the outbox. Only Billium can execute it or confirm settlement. */
final readonly class BilliumCheckoutPayment
{
    public function __construct(
        private ExecutionScope $scope,
        private string $merchantAccountRef,
        private string $bindingRevision,
        private int $routingEpoch,
        private string $executionProfile,
    ) {}

    #[\NoDiscard]
    public function prepare(CheckoutPaymentIntent $intent): ExecutePayment
    {
        if ($intent->sellerRef !== $this->scope->sellerRef || $intent->environment !== $this->scope->environment) {
            throw new InvalidArgumentException('Order and merchant scopes differ.');
        }

        $money = new Money($intent->total->toInt(), Currency::of($intent->total->currency));
        $command = (new Codec())->decode(json_encode([
            'schema' => ExecutePayment::SCHEMA,
            'commandKey' => $intent->operationId,
            'operationRef' => $intent->operationId,
            'operationKind' => 'charge',
            'installationRef' => $this->scope->installationRef,
            'sellerRef' => $intent->sellerRef,
            'environment' => $intent->environment,
            'source' => [
                'context' => $this->scope->intentOwnerNamespace,
                'intentRef' => $intent->operationId,
                'orderRef' => $intent->orderId,
            ],
            'executionProfile' => $this->executionProfile,
            'routingEpoch' => $this->routingEpoch,
            'merchantAccountRef' => $this->merchantAccountRef,
            'bindingRevision' => $this->bindingRevision,
            'requestedAt' => $intent->acceptedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'money' => $money->toWire(),
        ], JSON_THROW_ON_ERROR));

        if (!$command instanceof ExecutePayment) {
            throw new LogicException('Expected a Billium payment command.');
        }

        return $command;
    }

    /** Correlation only. The requested amount is not proof of money received. */
    #[\NoDiscard]
    public function matchesOperation(CheckoutPaymentIntent $intent, ExecutionStatus $status): bool
    {
        $command = $this->prepare($intent);

        return $status->installationRef === $command->installationRef
            && $status->environment === $command->environment
            && $status->sellerRef === $command->sellerRef
            && $status->merchantAccountRef === $command->merchantAccountRef
            && $status->bindingRevision === $command->bindingRevision
            && $status->operationRef === $command->operationRef
            && $status->rootOperationRef === $command->operationRef
            && $status->operationKind === $command->operationKind
            && $status->requested->currency->code === $command->money->currency->code
            && $status->requested->minor === $command->money->minor;
    }
}
