<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Unit;

use Billium\Contracts\Data\Envelopes\ExecutionStatus;
use Billium\Execution\Data\ExecutionScope;
use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Billing\Application\Services\HamiltonTariffPriceCalculator;
use FlexCrm\Modules\Billing\Domain\Contracts\PricingQuoteRepository;
use FlexCrm\Modules\Billing\Domain\ValueObjects\CheckoutPaymentIntent;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Modules\Billing\Infrastructure\Payment\BilliumCheckoutPayment;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CheckoutPaymentTest extends TestCase
{
    private function quote(int $seats, string $seller = 'flexcrm'): TariffQuoteBreakdown
    {
        $quotes = $this->createStub(PricingQuoteRepository::class);
        $clock = static fn () => new DateTimeImmutable('2026-04-01T00:00:00Z');

        return (new HamiltonTariffPriceCalculator(quotes: $quotes, clock: $clock))->calculate([
            'account_id' => UuidV7::generate(),
            'catalog_version_id' => UuidV7::generate(),
            'effective_at' => $clock(),
            'lock_quote' => true,
            'software_registry_exempt' => true,
            'items' => [[
                'slot_key' => 'plan:base',
                'seller_ref' => $seller,
                'quantity' => $seats,
                'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 149000]],
            ]],
        ]);
    }

    private function order(TariffQuoteBreakdown $first, TariffQuoteBreakdown $second): CheckoutPaymentIntent
    {
        return CheckoutPaymentIntent::fromLockedQuotes(
            UuidV7::generate(), UuidV7::generate(), 'payer', 'flexcrm', 'test',
            new DateTimeImmutable('2026-04-01T00:01:00Z'),
            [UuidV7::generate() => $first, UuidV7::generate() => $second],
        );
    }

    public function testOneCommandForTwoAccountsAndOnlyTheMatchingOperation(): void
    {
        $order = $this->order($this->quote(10), $this->quote(3));
        $scope = new ExecutionScope('central', 'flexcrm', 'test', 'billing');
        $payment = new BilliumCheckoutPayment($scope, 'merchant', 'rev-1', 1, 'standalone-billium');
        $command = $payment->prepare($order);
        self::assertEquals($command, $payment->prepare($order));
        self::assertSame($order->orderId, $command->source->orderRef);
        self::assertSame($order->operationId, $command->commandKey);
        self::assertSame(1_937_000, $command->money->minor);
        self::assertSame('RUB', $command->money->currency->code);

        $status = (object) [
            'installationRef' => 'central', 'sellerRef' => 'flexcrm', 'environment' => 'test',
            'operationRef' => $order->operationId, 'rootOperationRef' => $order->operationId,
            'merchantAccountRef' => 'merchant', 'bindingRevision' => 'rev-1', 'operationKind' => 'charge',
            'requested' => $command->money->toWire(), 'status' => 'pending', 'revision' => 1,
            'capabilityVersion' => '1', 'driverContractVersion' => '1',
            'capacity' => (object) [], 'delivery' => (object) [], 'recovery' => (object) [],
        ];
        self::assertTrue($payment->matchesOperation($order, ExecutionStatus::fromRaw($status)));
        foreach ([
            'operationRef' => UuidV7::generate(),
            'merchantAccountRef' => 'other',
            'environment' => 'live',
            'requested' => ['currency' => 'RUB', 'amount' => '19370.01'],
        ] as $key => $value) {
            $other = clone $status;
            $other->{$key} = $value;
            self::assertFalse($payment->matchesOperation($order, ExecutionStatus::fromRaw($other)));
        }
    }

    public function testCannotBillOneQuoteTwice(): void
    {
        $quote = $this->quote(10);
        $this->expectException(InvalidArgumentException::class);
        $this->order($quote, $quote);
    }

    public function testCannotMixSellers(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->order($this->quote(10), $this->quote(3, 'other'));
    }
}
