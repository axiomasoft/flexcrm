<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Contracts;

/**
 * ACL Contract 1/5 isolating `axiomasoft/commerz` catalog search and sellable variant lookup.
 */
interface CommerzCatalogGateway
{
    /**
     * @return array{
     *     items: list<array{
     *         product_id: string,
     *         variant_id: string,
     *         sku: string,
     *         title: string,
     *         currency: string,
     *         unit_minor: int,
     *         status: string,
     *     }>,
     *     next_cursor: ?string,
     * }
     */
    public function searchProducts(
        string $companyId,
        string $query,
        ?string $categoryCode = null,
        int $limit = 20,
        ?string $after = null,
    ): array;

    /**
     * @return array{
     *     product_id: string,
     *     variant_id: string,
     *     sku: string,
     *     title: string,
     *     currency: string,
     *     unit_minor: int,
     *     status: string,
     * }|null
     */
    public function findSellableVariant(string $companyId, string $variantId): ?array;
}
