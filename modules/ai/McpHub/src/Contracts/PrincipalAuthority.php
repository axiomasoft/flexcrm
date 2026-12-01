<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

interface PrincipalAuthority
{
    public function permits(McpCallContext $context): bool;
}
