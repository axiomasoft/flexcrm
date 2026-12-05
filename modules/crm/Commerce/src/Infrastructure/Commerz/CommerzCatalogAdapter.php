<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Commerz;

use Axiomasoft\Commerz\Contracts\CommerzException;
use Closure;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzCatalogGateway;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * ACL Adapter 1/5 encapsulating `axiomasoft/commerz` catalog search & variant resolution.
 * All internal `Axiomasoft\Commerz\*` exceptions are translated into `DomainProblem` (`commerce.*`).
 */
final readonly class CommerzCatalogAdapter implements CommerzCatalogGateway
{
    /** @var (Closure(): ConnectionInterface)|null */
    private ?Closure $connection;

    /**
     * @param  ConnectionInterface|(Closure(): ConnectionInterface)|null  $connection
     */
    public function __construct(
        ConnectionInterface|Closure|null $connection = null,
        private ?object $commerzCatalogDriver = null,
    ) {
        $this->connection = match (true) {
            $connection instanceof Closure => $connection,
            $connection instanceof ConnectionInterface => static fn (): ConnectionInterface => $connection,
            default => null,
        };
    }

    public function searchProducts(
        string $companyId,
        string $query,
        ?string $categoryCode = null,
        int $limit = 20,
        ?string $after = null,
    ): array {
        $clampedLimit = max(1, min(100, $limit));

        try {
            if ($this->commerzCatalogDriver !== null && method_exists($this->commerzCatalogDriver, 'searchProducts')) {
                /** @var array{items?: list<array<string, mixed>>, next_cursor?: ?string} $raw */
                $raw = $this->commerzCatalogDriver->searchProducts($companyId, $query, $categoryCode, $clampedLimit, $after);
                $items = [];
                foreach ($raw['items'] ?? [] as $row) {
                    $items[] = $this->normalizeItem($row);
                }

                return [
                    'items' => $items,
                    'next_cursor' => isset($raw['next_cursor']) && is_string($raw['next_cursor']) ? $raw['next_cursor'] : null,
                ];
            }

            if ($this->connection === null) {
                return ['items' => [], 'next_cursor' => null];
            }

            $db = ($this->connection)();
            $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($query)).'%';
            $rows = $db->select(
                <<<'SQL'
                SELECT p.id AS product_id, v.id AS variant_id, v.sku, p.name::text AS title,
                       COALESCE(s.default_currency, 'RUB') AS currency,
                       COALESCE(pr.amount_minor, 0)::bigint AS unit_minor,
                       v.status
                FROM commerce.cmz_products p
                JOIN commerce.cmz_variants v ON v.product_id = p.id
                JOIN commerce.cmz_listings l ON l.product_id = p.id AND l.status = 'published'
                JOIN commerce.tcom_company_stores s ON s.channel_id = l.channel_id AND s.company_id = CAST(? AS uuid) AND s.is_active = true
                LEFT JOIN LATERAL (
                    SELECT pr.amount_minor
                    FROM commerce.cmz_prices pr
                    JOIN commerce.cmz_price_lists pl ON pl.id = pr.price_list_id
                    JOIN commerce.cmz_price_list_channels plc
                        ON plc.price_list_id = pl.id AND plc.channel_id = s.channel_id
                    WHERE pr.sellable_ref = ('variant:' || v.id::text)
                      AND pr.currency = COALESCE(s.default_currency, 'RUB')
                    ORDER BY pl.priority DESC
                    LIMIT 1
                ) pr ON true
                WHERE (? = '' OR p.name::text ILIKE ? OR v.sku ILIKE ?)
                  AND (?::text IS NULL OR v.id::text > ?)
                ORDER BY v.id ASC
                LIMIT ?
                SQL,
                [$companyId, trim($query), $pattern, $pattern, $after, $after, $clampedLimit],
                false,
            );

            $items = [];
            foreach ($rows as $row) {
                $items[] = $this->normalizeItem((array) $row);
            }

            $nextCursor = count($items) === $clampedLimit ? $items[count($items) - 1]['variant_id'] : null;

            return ['items' => $items, 'next_cursor' => $nextCursor];
        } catch (Throwable $error) {
            throw self::mapCommerzFailure($error);
        }
    }

    public function findSellableVariant(string $companyId, string $variantId): ?array
    {
        try {
            if ($this->commerzCatalogDriver !== null && method_exists($this->commerzCatalogDriver, 'findSellableVariant')) {
                $raw = $this->commerzCatalogDriver->findSellableVariant($companyId, $variantId);

                return is_array($raw) ? $this->normalizeItem($raw) : null;
            }

            if ($this->connection === null) {
                return null;
            }

            $row = ($this->connection)()->selectOne(
                <<<'SQL'
                SELECT p.id AS product_id, v.id AS variant_id, v.sku, p.name::text AS title,
                       COALESCE(s.default_currency, 'RUB') AS currency,
                       COALESCE(pr.amount_minor, 0)::bigint AS unit_minor,
                       v.status
                FROM commerce.cmz_variants v
                JOIN commerce.cmz_products p ON p.id = v.product_id
                JOIN commerce.cmz_listings l ON l.product_id = p.id AND l.status = 'published'
                JOIN commerce.tcom_company_stores s ON s.channel_id = l.channel_id AND s.company_id = CAST(? AS uuid) AND s.is_active = true
                LEFT JOIN LATERAL (
                    SELECT pr.amount_minor
                    FROM commerce.cmz_prices pr
                    JOIN commerce.cmz_price_lists pl ON pl.id = pr.price_list_id
                    JOIN commerce.cmz_price_list_channels plc
                        ON plc.price_list_id = pl.id AND plc.channel_id = s.channel_id
                    WHERE pr.sellable_ref = ('variant:' || v.id::text)
                      AND pr.currency = COALESCE(s.default_currency, 'RUB')
                    ORDER BY pl.priority DESC
                    LIMIT 1
                ) pr ON true
                WHERE v.id = CAST(? AS uuid)
                LIMIT 1
                SQL,
                [$companyId, $variantId],
                false,
            );

            return $row !== null ? $this->normalizeItem((array) $row) : null;
        } catch (Throwable $error) {
            throw self::mapCommerzFailure($error);
        }
    }

    /**
     * Translates any `Axiomasoft\Commerz\*` or `Commerz\*` internal exception into `DomainProblem`
     * without leaking internal vendor exception classes or stack traces.
     */
    public static function mapCommerzFailure(Throwable $error): DomainProblem
    {
        if ($error instanceof DomainProblem) {
            return $error;
        }

        if ($error instanceof CommerzException || str_starts_with($error::class, 'Axiomasoft\\Commerz\\') || str_starts_with($error::class, 'Commerz\\')) {
            $msg = strtolower($error->getMessage());
            if (str_contains($msg, 'not found') || str_contains($msg, 'missing') || $error->getCode() === 404) {
                return CommerceProblems::missing('Commerce catalog/billing entity was not found.');
            }
            if (str_contains($msg, 'denied') || str_contains($msg, 'forbidden') || $error->getCode() === 403) {
                return CommerceProblems::denied('Commerce operation is not permitted.');
            }
            if (str_contains($msg, 'invalid') || str_contains($msg, 'validation') || $error->getCode() === 422) {
                return CommerceProblems::invalid('Commerce upstream rejected invalid request data.');
            }
            if (str_contains($msg, 'conflict') || str_contains($msg, 'stock') || $error->getCode() === 409) {
                return CommerceProblems::conflict('Commerce upstream state conflict.');
            }

            return CommerceProblems::fromCode('commerz_gateway_failure', 502, 'Commerce gateway operation failed.');
        }

        return CommerceProblems::fromCode('commerz_gateway_failure', 502, 'Commerce gateway operation failed.');
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{
     *     product_id: string,
     *     variant_id: string,
     *     sku: string,
     *     title: string,
     *     currency: string,
     *     unit_minor: int,
     *     status: string,
     * }
     */
    private function normalizeItem(array $row): array
    {
        return [
            'product_id' => (string) ($row['product_id'] ?? ''),
            'variant_id' => (string) ($row['variant_id'] ?? ''),
            'sku' => (string) ($row['sku'] ?? ''),
            'title' => (string) ($row['title'] ?? ''),
            'currency' => strtoupper((string) ($row['currency'] ?? 'RUB')),
            'unit_minor' => ZeroFloatAssertion::parseMinorUnitsInt($row['unit_minor'] ?? 0),
            'status' => (string) ($row['status'] ?? 'active'),
        ];
    }
}
