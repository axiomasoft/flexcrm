<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\Wire;

use FlexChassis\Wire\Client\WireTransportException;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use FlexCrm\Modules\McpHub\Contracts\OperationInvoker;
use FlexCrm\Modules\McpHub\Contracts\ToolDescriptor;
use FlexCrm\Modules\McpHub\Contracts\ToolResult;
use FlexCrm\Modules\McpHub\Contracts\ToolRiskClass;
use stdClass;

final readonly class WireOperationInvoker implements OperationInvoker
{
    /** @param array<string, array{cell: string, operation: WireOperation, schema: string}> $operations */
    public function __construct(private McpWireClient $wire, private array $operations) {}

    public function supports(ToolDescriptor $tool): bool
    {
        return $tool->risk === ToolRiskClass::Read && ($this->operations[$tool->name]['schema'] ?? null) === $tool->schemaJson();
    }

    public function invoke(McpCallContext $context, ToolDescriptor $tool, stdClass $arguments): ToolResult
    {
        if (!$this->supports($tool)) {
            return ToolResult::error('tool_unavailable');
        }
        ['cell' => $cell, 'operation' => $operation] = $this->operations[$tool->name];
        try {
            $result = $this->wire->call($context, $cell, $operation, $arguments);
        } catch (WireError|WireTransportException) {
            return ToolResult::error('operation_unavailable');
        }

        return match (true) {
            $result->outcome === WireOutcome::Applied && $result->data !== null => new ToolResult($result->data),
            $result->status === 403 || $result->status === 404 => ToolResult::error('tool_unavailable'),
            default => ToolResult::error('operation_rejected'),
        };
    }
}
