<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Mcp;

use RuntimeException;
use stdClass;

final class TenantCommerceMcpContributor
{
    public const SLOT = 'app:commerce';

    private const TOOLS = [
        'commerce_search_catalog',
        'commerce_get_quote',
        'commerce_list_orders',
        'commerce_create_quote_request',
        'commerce_stage_quote',
        'commerce_submit_quote_for_approval',
        'commerce_convert_quote_to_order',
        'commerce_create_draft_order',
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
