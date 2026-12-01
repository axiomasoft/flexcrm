<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\KnowKit;

use Closure;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Contracts\ToolDescriptor;
use FlexCrm\Modules\McpHub\Contracts\ToolResult;
use KnowKit\Bridge\Mcp\Server\AuthenticatedMcpContext;
use KnowKit\Bridge\Mcp\Server\McpTool;
use KnowKit\Bridge\Mcp\Server\McpValidationException;
use KnowKit\Domain\Contract\StrictJson;
use LogicException;

final readonly class KnowKitToolAdapter implements McpTool
{
    /** @param (Closure(): ToolResult)|null $execute */
    public function __construct(private ToolDescriptor $tool, private ?Closure $execute = null) {}

    public function name(): string
    {
        return $this->tool->wireName;
    }

    public function description(): string
    {
        return $this->tool->description;
    }

    public function inputSchema(): array
    {
        // Keep the host's object/array types through full JSON Schema validation for calls.
        if ($this->execute !== null) {
            return ['type' => 'object', 'additionalProperties' => false];
        }

        return json_decode(json_encode($this->tool->schema(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    public function execute(AuthenticatedMcpContext $context, array $arguments): array
    {
        if ($this->execute === null) {
            throw new LogicException('A discovery tool cannot execute.');
        }
        try {
            $result = ($this->execute)();
        } catch (McpFailure $error) {
            throw new McpValidationException($error->getMessage(), ['httpStatus' => $error->status], $error->getCode());
        }

        return [
            'resultType' => $result->inputRequired && !$result->isError ? 'input_required' : 'complete',
            'toolError' => $result->isError,
            'toolContent' => StrictJson::decode(json_encode($result->content, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
        ];
    }
}
