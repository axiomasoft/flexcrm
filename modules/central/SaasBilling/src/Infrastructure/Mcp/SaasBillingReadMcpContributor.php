<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Mcp;

use RuntimeException;
use stdClass;

final class SaasBillingReadMcpContributor
{
    /** @return list<stdClass> */
    public function descriptors(): array
    {
        $path = dirname(__DIR__, 6).'/contracts/central/wire.json';
        $contract = json_decode((string) file_get_contents($path), flags: JSON_THROW_ON_ERROR);
        $tools = $contract->mcp_tools;
        if (array_column($tools, 'name') !== ['billing.get_account_balance', 'billing.list_invoices']
            || array_column($tools, 'risk_class') !== ['read', 'read']) {
            throw new RuntimeException('Unexpected SaaS Billing MCP catalog.');
        }

        return $tools;
    }
}
