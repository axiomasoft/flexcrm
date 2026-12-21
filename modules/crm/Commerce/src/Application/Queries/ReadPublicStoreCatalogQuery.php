<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

/**
 * Public storefront catalog listing scoped to the verified host's active release store binding.
 *
 * Isolates products, prices, and stock availability by (companyId, storeId, priceChannelId, fulfillmentRef).
 */
#[Operation(id: 'commerce.public.catalog', transactional: false, summary: 'List public storefront catalog products for the active site release.')]
final readonly class ReadPublicStoreCatalogQuery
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
     *   variants?: list<array<string, mixed>>
     * }> $catalogSnapshot
     * @return array{
     *   siteId: string,
     *   releaseId: string,
     *   storeId: string,
     *   priceChannelId: string,
     *   fulfillmentRef: string,
     *   categories: list<string>,
     *   items: list<array{
     *     code: string,
     *     title: string,
     *     category: string,
     *     currency: string,
     *     priceMinor: int,
     *     inStock: bool,
     *     availableQty: int,
     *     isDigital: bool,
     *     variantCount: int
     *   }>,
     *   nextCursor: ?string
     * }
     */
    public function execute(
        ConnectionInterface $db,
        string $companyId,
        string $siteId,
        array $catalogSnapshot,
        ?string $q = null,
        ?string $category = null,
        ?string $cursor = null,
        int $limit = 20,
    ): array {
        $binding = $this->resolveActiveBinding($db, $companyId, $siteId);
        $limit = max(1, min(100, $limit));
        $showOutOfStock = (bool) ($binding['configuration']['showOutOfStock'] ?? true);

        $categories = [];
        $filtered = [];
        $qNorm = $q !== null ? mb_strtolower(trim($q)) : null;
        $catNorm = $category !== null ? mb_strtolower(trim($category)) : null;

        foreach ($catalogSnapshot as $item) {
            if (strtolower($item['storeId']) !== $binding['storeId']
                || strtolower($item['priceChannelId']) !== $binding['priceChannelId']) {
                continue;
            }
            if (array_key_exists('visible', $item) && !$item['visible']) {
                continue;
            }

            $availableQty = max(0, (int) $item['availableQty']);
            $isDigital = (bool) ($item['isDigital'] ?? false);
            $inStock = $isDigital || $availableQty > 0;

            if (!$inStock && !$showOutOfStock) {
                continue;
            }

            $categories[$item['category']] = true;

            if ($catNorm !== null && $catNorm !== '' && mb_strtolower($item['category']) !== $catNorm) {
                continue;
            }
            if ($qNorm !== null && $qNorm !== ''
                && !str_contains(mb_strtolower($item['title']), $qNorm)
                && !str_contains(mb_strtolower($item['code']), $qNorm)) {
                continue;
            }

            $filtered[] = [
                'id' => $item['id'],
                'code' => $item['code'],
                'title' => $item['title'],
                'category' => $item['category'],
                'currency' => strtoupper($item['currency']),
                'priceMinor' => (int) $item['priceMinor'],
                'inStock' => $inStock,
                'availableQty' => $availableQty,
                'isDigital' => $isDigital,
                'variantCount' => count($item['variants'] ?? []),
            ];
        }

        usort($filtered, static function (array $a, array $b): int {
            $cmp = strcmp($a['title'], $b['title']);

            return $cmp !== 0 ? $cmp : strcmp($a['id'], $b['id']);
        });

        if ($cursor !== null && $cursor !== '') {
            $filtered = array_values(array_filter(
                $filtered,
                static fn (array $row): bool => strcmp($row['title'].'|'.$row['id'], $cursor) > 0,
            ));
        }

        $hasMore = count($filtered) > $limit;
        $page = array_slice($filtered, 0, $limit);
        $nextCursor = null;
        if ($hasMore && $page !== []) {
            $last = $page[array_key_last($page)];
            $nextCursor = $last['title'].'|'.$last['id'];
        }

        $projected = array_map(static fn (array $row): array => [
            'code' => $row['code'],
            'title' => $row['title'],
            'category' => $row['category'],
            'currency' => $row['currency'],
            'priceMinor' => $row['priceMinor'],
            'inStock' => $row['inStock'],
            'availableQty' => $row['availableQty'],
            'isDigital' => $row['isDigital'],
            'variantCount' => $row['variantCount'],
        ], $page);

        $catList = array_keys($categories);
        sort($catList);

        return [
            'siteId' => $binding['siteId'],
            'releaseId' => $binding['releaseId'],
            'storeId' => $binding['storeId'],
            'priceChannelId' => $binding['priceChannelId'],
            'fulfillmentRef' => $binding['fulfillmentRef'],
            'categories' => $catList,
            'items' => $projected,
            'nextCursor' => $nextCursor,
        ];
    }

    /**
     * @return array{siteId: string, releaseId: string, storeId: string, priceChannelId: string, fulfillmentRef: string, configuration: array<string, mixed>}
     */
    private function resolveActiveBinding(ConnectionInterface $db, string $companyId, string $siteId): array
    {
        $row = $db->selectOne(
            'SELECT b.site_id AS "siteId", b.release_id AS "releaseId", b.store_id AS "storeId",'
            .' b.price_channel_id AS "priceChannelId", b.fulfillment_ref AS "fulfillmentRef", b.configuration'
            .' FROM sites.sites s'
            .' JOIN sites.store_bindings b'
            .'   ON b.company_id = s.company_id AND b.site_id = s.id AND b.release_id = s.active_release_id'
            .' WHERE s.company_id = ?::uuid AND s.id = ?::uuid AND s.active_release_id IS NOT NULL',
            [$companyId, $siteId],
        );

        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'commerce.store_binding_not_found', 'No active store binding for this site.');
        }

        return [
            'siteId' => strtolower((string) $row->siteId),
            'releaseId' => strtolower((string) $row->releaseId),
            'storeId' => strtolower((string) $row->storeId),
            'priceChannelId' => strtolower((string) $row->priceChannelId),
            'fulfillmentRef' => (string) $row->fulfillmentRef,
            'configuration' => is_string($row->configuration)
                ? (array) json_decode($row->configuration, true, 512, JSON_THROW_ON_ERROR)
                : (array) $row->configuration,
        ];
    }
}
