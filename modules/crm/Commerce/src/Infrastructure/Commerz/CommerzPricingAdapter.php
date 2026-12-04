<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Commerz;

use Axiomasoft\Commerz\Contracts\CommerzException;
use Closure;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzPricingGateway;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * ACL Adapter 2/5 encapsulating `axiomasoft/commerz` pricing & price-list resolution with zero floats.
 */
final readonly class CommerzPricingAdapter implements CommerzPricingGateway
{
    /** @var (Closure(): ConnectionInterface)|null */
    private ?Closure $connection;

    /**
     * @param  ConnectionInterface|(Closure(): ConnectionInterface)|null  $connection
     */
    public function __construct(
        ConnectionInterface|Closure|null $connection = null,
        private ?object $commerzPricingDriver = null,
    ) {
        $this->connection = match (true) {
            $connection instanceof Closure => $connection,
            $connection instanceof ConnectionInterface => static fn (): ConnectionInterface => $connection,
            default => null,
        };
    }

    public function resolvePrice(
        string $companyId,
        string $variantId,
        string $qtyFixed6,
        string $currency = 'RUB',
        ?string $priceListId = null,
        ?string $customerRef = null,
    ): array {
        ZeroFloatAssertion::parseExactDecimal($qtyFixed6, 6, 'qty_fixed6');
        $normalizedCurrency = strtoupper(trim($currency));

        try {
            if ($this->commerzPricingDriver !== null && method_exists($this->commerzPricingDriver, 'resolvePrice')) {
                /** @var array<string, mixed> $raw */
                $raw = $this->commerzPricingDriver->resolvePrice(
                    $companyId,
                    $variantId,
                    $qtyFixed6,
                    $normalizedCurrency,
                    $priceListId,
                    $customerRef,
                );

                return [
                    'variant_id' => (string) ($raw['variant_id'] ?? $variantId),
                    'unit_minor' => ZeroFloatAssertion::parseMinorUnitsInt($raw['unit_minor'] ?? 0),
                    'currency' => strtoupper((string) ($raw['currency'] ?? $normalizedCurrency)),
                    'discount_minor' => ZeroFloatAssertion::parseMinorUnitsInt($raw['discount_minor'] ?? 0),
                    'price_list_id' => isset($raw['price_list_id']) && is_string($raw['price_list_id']) ? $raw['price_list_id'] : $priceListId,
                ];
            }

            if ($this->connection === null) {
                throw CommerceProblems::missing(sprintf('Price for variant "%s" is unavailable.', $variantId));
            }

            $row = ($this->connection)()->selectOne(
                <<<'SQL'
                SELECT pr.amount_minor, pr.currency, pr.price_list_id
                FROM commerce.cmz_prices pr
                JOIN commerce.cmz_price_lists pl ON pl.id = pr.price_list_id
                JOIN commerce.cmz_price_list_channels plc ON plc.price_list_id = pl.id
                JOIN commerce.tcom_company_stores s ON s.channel_id = plc.channel_id AND s.company_id = CAST(? AS uuid) AND s.is_active = true
                WHERE pr.sellable_ref = ('variant:' || ?)
                  AND pr.currency = ?
                  AND (?::uuid IS NULL OR pl.id = CAST(? AS uuid))
                ORDER BY pl.priority DESC
                LIMIT 1
                SQL,
                [$companyId, $variantId, $normalizedCurrency, $priceListId, $priceListId],
                false,
            );

            if ($row === null) {
                throw CommerceProblems::missing(sprintf('No active price found for variant "%s" in %s.', $variantId, $normalizedCurrency));
            }

            $rowArr = (array) $row;

            return [
                'variant_id' => $variantId,
                'unit_minor' => ZeroFloatAssertion::parseMinorUnitsInt($rowArr['amount_minor']),
                'currency' => strtoupper((string) $rowArr['currency']),
                'discount_minor' => 0,
                'price_list_id' => isset($rowArr['price_list_id']) ? (string) $rowArr['price_list_id'] : $priceListId,
            ];
        } catch (CommerzException|Throwable $error) {
            throw CommerzCatalogAdapter::mapCommerzFailure($error);
        }
    }
}
