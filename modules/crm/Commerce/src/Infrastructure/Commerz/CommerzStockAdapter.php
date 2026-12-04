<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Commerz;

use Axiomasoft\Commerz\Contracts\CommerzException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzStockGateway;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * ACL Adapter 3/5 encapsulating `axiomasoft/commerz` warehouse stock availability & reservations.
 */
final readonly class CommerzStockAdapter implements CommerzStockGateway
{
    /** @var (Closure(): ConnectionInterface)|null */
    private ?Closure $connection;

    /**
     * @param  ConnectionInterface|(Closure(): ConnectionInterface)|null  $connection
     */
    public function __construct(
        ConnectionInterface|Closure|null $connection = null,
        private ?object $commerzStockDriver = null,
    ) {
        $this->connection = match (true) {
            $connection instanceof Closure => $connection,
            $connection instanceof ConnectionInterface => static fn (): ConnectionInterface => $connection,
            default => null,
        };
    }

    public function checkAvailability(
        string $companyId,
        string $variantId,
        ?string $warehouseId = null,
    ): array {
        try {
            if ($this->commerzStockDriver !== null && method_exists($this->commerzStockDriver, 'checkAvailability')) {
                /** @var array<string, mixed> $raw */
                $raw = $this->commerzStockDriver->checkAvailability($companyId, $variantId, $warehouseId);
                $avail = ZeroFloatAssertion::parseExactDecimal($raw['available_qty_fixed6'] ?? '0', 6, 'available_qty_fixed6');
                $reserved = ZeroFloatAssertion::parseExactDecimal($raw['reserved_qty_fixed6'] ?? '0', 6, 'reserved_qty_fixed6');

                return [
                    'variant_id' => $variantId,
                    'warehouse_id' => isset($raw['warehouse_id']) && is_string($raw['warehouse_id']) ? $raw['warehouse_id'] : $warehouseId,
                    'available_qty_fixed6' => (string) $avail->toScale(6, RoundingMode::HalfUp),
                    'reserved_qty_fixed6' => (string) $reserved->toScale(6, RoundingMode::HalfUp),
                    'in_stock' => $avail->isPositive(),
                ];
            }

            if ($this->connection === null) {
                return [
                    'variant_id' => $variantId,
                    'warehouse_id' => $warehouseId,
                    'available_qty_fixed6' => '0.000000',
                    'reserved_qty_fixed6' => '0.000000',
                    'in_stock' => false,
                ];
            }

            $row = ($this->connection)()->selectOne(
                <<<'SQL'
                SELECT COALESCE(SUM(sl.available_qty), 0)::text AS available_qty,
                       COALESCE(SUM(sl.reserved_qty), 0)::text AS reserved_qty
                FROM commerce.cmz_stock_levels sl
                JOIN commerce.tcom_company_stores s ON s.channel_id = sl.channel_id AND s.company_id = CAST(? AS uuid) AND s.is_active = true
                WHERE sl.sellable_ref = ('variant:' || ?)
                  AND (?::uuid IS NULL OR sl.warehouse_id = CAST(? AS uuid))
                SQL,
                [$companyId, $variantId, $warehouseId, $warehouseId],
                false,
            );

            $rowArr = $row !== null ? (array) $row : [];
            $avail = BigDecimal::of((string) ($rowArr['available_qty'] ?? '0'))->toScale(6, RoundingMode::HalfUp);
            $reserved = BigDecimal::of((string) ($rowArr['reserved_qty'] ?? '0'))->toScale(6, RoundingMode::HalfUp);

            return [
                'variant_id' => $variantId,
                'warehouse_id' => $warehouseId,
                'available_qty_fixed6' => (string) $avail,
                'reserved_qty_fixed6' => (string) $reserved,
                'in_stock' => $avail->isPositive(),
            ];
        } catch (CommerzException|Throwable $error) {
            throw CommerzCatalogAdapter::mapCommerzFailure($error);
        }
    }

    public function reserveStock(string $companyId, string $orderId, array $items): array
    {
        try {
            if ($this->commerzStockDriver !== null && method_exists($this->commerzStockDriver, 'reserveStock')) {
                /** @var array{reservation_ref?: string, reserved?: bool} $raw */
                $raw = $this->commerzStockDriver->reserveStock($companyId, $orderId, $items);

                return [
                    'reservation_ref' => (string) ($raw['reservation_ref'] ?? 'res:'.$orderId),
                    'reserved' => (bool) ($raw['reserved'] ?? true),
                ];
            }

            return [
                'reservation_ref' => 'res:'.$orderId,
                'reserved' => true,
            ];
        } catch (CommerzException|Throwable $error) {
            throw CommerzCatalogAdapter::mapCommerzFailure($error);
        }
    }
}
