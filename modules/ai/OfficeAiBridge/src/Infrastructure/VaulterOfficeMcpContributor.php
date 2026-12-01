<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\McpHub\Contracts\McpToolContributor;
use FlexCrm\Modules\McpHub\Infrastructure\Repositories\PublishedToolCatalog;

final readonly class VaulterOfficeMcpContributor implements McpToolContributor
{
    public const SLOT = 'flexcrm.ai.mcp_tool_contributors';

    public function __construct(private JcsCanonicalizer $jcs) {}

    public function descriptors(): iterable
    {
        $catalog = new PublishedToolCatalog(base_path('../../contracts/files/office-ai-mcp-tools.json'), $this->jcs);
        yield from $catalog->descriptors();
    }
}
