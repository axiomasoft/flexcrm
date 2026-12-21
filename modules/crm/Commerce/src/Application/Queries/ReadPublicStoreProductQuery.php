<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

/**
 * Public storefront product detail query scoped to the active release's store binding.
 *
 * Returns 404 for unknown codes or products belonging to another store / price channel.
 */
#[Operation(id: 'commerce.public.product', transactional: false, summary: 'Read a public storefront product detail with variants and attributes.')]
final readonly class ReadPublicStoreProductQuery
{
    /**
     * @param list<array{
     *   id: string,
     *   code: string,
     *   title: string,
     *   category: string,
     *   storeId: string,
     *   priceChannelId: string,
     *   currency: string,
     *   priceMinor: int,
     *   availableQty: int,
     *   isDigital?: bool,
     *   visible?: bool,
     *   description?: string,
     *   attributes?: array<string, scalar>,
     *   variants?: list<array{code: string, title: string, priceMinor: int, availableQty: int}>
     * }> $catalogSnapshot
     * @return array{
     *   siteId: string,
     *   releaseId: string,
     *   storeId: string,
     *   code: string,
     *   title: string,
     *   category: string,
     *   description: string,
     *   currency: string,
     *   priceMinor: int,
     *   inStock: bool,
     *   availableQty: int,
     *   isDigital: bool,
     *   attributes: array<string, scalar>,
     *   variants: list<array{code: string, title: string, priceMinor: int, inStock: bool, availableQty: int}>
     * }
     */
    public function execute(
        ConnectionInterface $db,
        string $companyId,
        string $siteId,
        string $productCode,
        array $catalogSnapshot,
    ): array {
        $row = $db->selectOne(
            'SELECT b.site_id AS "siteId", b.release_id AS "releaseId", b.store_id AS "storeId",'
            .' b.price_channel_id AS "priceChannelId", b.configuration'
            .' FROM sites.sites s'
            .' JOIN sites.store_bindings b'
            .'   ON b.company_id = s.company_id AND b.site_id = s.id AND b.release_id = s.active_release_id'
            .' WHERE s.company_id = ?::uuid AND s.id = ?::uuid AND s.active_release_id IS NOT NULL',
            [$companyId, $siteId],
        );

        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'commerce.store_binding_not_found', 'No active store binding for this site.');
        }

        $storeId = strtolower((string) $row->storeId);
        $priceChannelId = strtolower((string) $row->priceChannelId);
        $config = is_string($row->configuration)
            ? (array) json_decode($row->configuration, true, 512, JSON_THROW_ON_ERROR)
            : (array) $row->configuration;
        $showOutOfStock = (bool) ($config['showOutOfStock'] ?? true);

        foreach ($catalogSnapshot as $item) {
            if ($item['code'] !== $productCode) {
                continue;
            }
            if (strtolower($item['storeId']) !== $storeId || strtolower($item['priceChannelId']) !== $priceChannelId) {
                continue;
            }
            if (array_key_exists('visible', $item) && !$item['visible']) {
                continue;
            }

            $availableQty = max(0, (int) $item['availableQty']);
            $isDigital = (bool) ($item['isDigital'] ?? false);
            $inStock = $isDigital || $availableQty > 0;

            if (!$inStock && !$showOutOfStock) {
                throw new DomainProblem(ProblemCategory::NotFound, 'commerce.public_product_not_found', 'Product not found in active storefront.');
            }

            $variants = [];
            foreach ($item['variants'] ?? [] as $v) {
                $vQty = max(0, (int) $v['availableQty']);
                $variants[] = [
                    'code' => (string) $v['code'],
                    'title' => (string) $v['title'],
                    'priceMinor' => (int) $v['priceMinor'],
                    'inStock' => $isDigital || $vQty > 0,
                    'availableQty' => $vQty,
                ];
            }

            return [
                'siteId' => strtolower((string) $row->siteId),
                'releaseId' => strtolower((string) $row->releaseId),
                'storeId' => $storeId,
                'code' => $item['code'],
                'title' => $item['title'],
                'category' => $item['category'],
                'description' => (string) ($item['description'] ?? ''),
                'currency' => strtoupper($item['currency']),
                'priceMinor' => (int) $item['priceMinor'],
                'inStock' => $inStock,
                'availableQty' => $availableQty,
                'isDigital' => $isDigital,
                'attributes' => $item['attributes'] ?? [],
                'variants' => $variants,
            ];
        }

        throw new DomainProblem(ProblemCategory::NotFound, 'commerce.public_product_not_found', 'Product not found in active storefront.');
    }
}
