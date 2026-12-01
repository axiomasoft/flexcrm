<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Application;

use FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\OfficePrincipal;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use stdClass;

interface OfficeMcpAuthority
{
    public function principal(McpCallContext $context): ?OfficePrincipal;

    public function maskedResult(OfficePrincipal $principal, stdClass $response): stdClass;

    /** Verify and record the human approval with both role snapshots. */
    public function approve(OfficePrincipal $principal, string $proposalId, string $digest): stdClass;
}
