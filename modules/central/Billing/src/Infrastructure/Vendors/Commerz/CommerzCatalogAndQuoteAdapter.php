<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Vendors\Commerz;

use Commerz\Outbox\Contracts\Outbox;
use Commerz\Ports\Prices\Contracts\DigitalDeliveryPort;
use Commerz\Ports\Prices\Contracts\PriceResolver;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Orders\Contracts\Orders;
use FlexCrm\Modules\Billing\Application\Contracts\TariffPriceCalculator;
use FlexCrm\Modules\Billing\Application\Services\MultiSellerOrderSplitterService;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteRequest;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Control Plane `Commerz` storefront, B2B quote approval, promotion guard, and Multi-Seller
 * order placement adapter on `'control_plane'` (`ADR-N22`, `S21`).
 *
 * Strictly uses `axiomasoft/tariffler` as sole owner of recurring agreements and revisions.
 * Promotional discounts apply exclusively to lines with `discountable === true` (all proration
 * lines carry `discountable === false`).
 */
final readonly class CommerzCatalogAndQuoteAdapter
{
    /**
     * Canonical `Commerz` SPI contracts integrated for Control Plane SKU storefront & B2B quotes (`S05` §5.2).
     *
     * @var array<string, string>
     */
    public const array SPI_CONTRACTS = [
        'products' => 'Commerz\\Catalog\\Products\\Contracts\\Products',
        'variants' => 'Commerz\\Catalog\\Products\\Contracts\\Variants',
        'storefront_projection' => 'Commerz\\Catalog\\Products\\Contracts\\StorefrontProjection',
        'price_resolver' => PriceResolver::class,
        'digital_delivery' => DigitalDeliveryPort::class,
        'b2b_quotes' => 'Commerz\\B2b\\Quotes\\Contracts\\B2bQuotes',
        'order_placement' => 'Commerz\\B2b\\Quotes\\Contracts\\OrderPlacementPort',
        'credit_accounts' => 'Commerz\\B2b\\Quotes\\Contracts\\CreditAccounts',
        'credit_limit_validator' => 'Commerz\\B2b\\Quotes\\Contracts\\CreditLimitValidator',
        'outbox' => Outbox::class,
    ];

    public function __construct(
        private TariffPriceCalculator $calculator,
        private MultiSellerOrderSplitterService $splitter,
        private ?PriceResolver $priceResolver = null,
        private ?DigitalDeliveryPort $digitalDelivery = null,
        private ?Orders $orders = null,
        private ?Checkout $checkout = null,
        private ?Outbox $outbox = null,
        private ?Container $container = null,
    ) {}

    /**
     * Prices a Control Plane tariff basket, applies optional promotion strictly to `discountable = true` lines,
     * and splits the result into Multi-Seller `OrderGroup #1` and `OrderGroup #2..N`.
     *
     * @return array{
     *     breakdown: TariffQuoteBreakdown,
     *     order_groups: list<array<string, mixed>>
     * }
     */
    #[\NoDiscard]
    public function priceAndSplitBasket(
        TariffQuoteRequest $request,
        int $promoDiscountBps = 0,
    ): array {
        $calculated = $this->calculator->calculate($request);
        if (!$calculated instanceof TariffQuoteBreakdown) {
            throw new InvalidArgumentException('TariffPriceCalculator must return a TariffQuoteBreakdown.');
        }

        $effective = $promoDiscountBps > 0
            ? $this->splitter->applyPromotionToDiscountableLines($calculated, $promoDiscountBps)
            : $calculated;

        $groups = $this->splitter->split($effective, 0);

        return [
            'breakdown' => $effective,
            'order_groups' => $groups,
        ];
    }

    /**
     * Exposes resolved live `Commerz\*` SPI collaborators for diagnostics and contract verification.
     *
     * @return array<string, object|null>
     */
    public function resolvedSpiBindings(): array
    {
        $resolved = [
            'price_resolver' => $this->priceResolver,
            'digital_delivery' => $this->digitalDelivery,
            'orders' => $this->orders,
            'checkout' => $this->checkout,
            'outbox' => $this->outbox,
        ];

        if ($this->container !== null) {
            foreach (self::SPI_CONTRACTS as $alias => $contractFqcn) {
                if (!array_key_exists($alias, $resolved) && $this->container->bound($contractFqcn)) {
                    $instance = $this->container->make($contractFqcn);
                    $resolved[$alias] = is_object($instance) ? $instance : null;
                }
            }
        }

        return $resolved;
    }
}
