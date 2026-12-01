<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Infrastructure\Mcp;

use RuntimeException;
use stdClass;

final class TenantCommerceMcpContributor
{
    public const SLOT = 'app:tenant_commerce';

    private const TOOLS = [
        'commerce.search_catalog',
        'commerce.get_quote',
        'commerce.list_orders',
        'commerce.create_quote_request',
        'commerce.stage_quote',
        'commerce.submit_quote_for_approval',
        'commerce.convert_quote_to_order',
        'commerce.create_draft_order',
    ];

    /** @param list<string> $activeSlots @return list<stdClass> */
    public function descriptors(array $activeSlots): array
    {
        if (!in_array(self::SLOT, $activeSlots, true)) {
            return [];
        }

        $path = dirname(__DIR__, 6).'/contracts/crm/tenant-commerce-mcp.json';
        $contract = json_decode((string) file_get_contents($path), flags: JSON_THROW_ON_ERROR);
        $tools = $contract->tools;
        if (array_column($tools, 'name') !== self::TOOLS) {
            throw new RuntimeException('Unexpected TenantCommerce MCP catalog.');
        }

        return $tools;
    }
}
