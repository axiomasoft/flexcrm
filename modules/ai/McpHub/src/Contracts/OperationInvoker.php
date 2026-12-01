<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

use stdClass;

interface OperationInvoker
{
    public function supports(ToolDescriptor $tool): bool;

    public function invoke(McpCallContext $context, ToolDescriptor $tool, stdClass $arguments): ToolResult;
}
