<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Actions;

use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Application\Services\ProgressiveToolContributor;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Contracts\OperationInvoker;
use FlexCrm\Modules\McpHub\Contracts\ToolDescriptor;
use FlexCrm\Modules\McpHub\Contracts\ToolResult;
use InvalidArgumentException;
use JsonException;
use stdClass;

final readonly class InvokeToolAction
{
    public function __construct(
        private ToolSchemaValidator $validator,
        private CanonicalJson $jcs,
        private OperationInvoker $invoker,
    ) {}

    /** @param array<string, ToolDescriptor> $authorized */
    public function execute(McpCallContext $context, array $authorized, string $name, stdClass $arguments): ToolResult
    {
        $this->validator->assertSafeTree($arguments);
        $target = $authorized[$name] ?? null;
        if ($target === null) {
            return ToolResult::error('tool_unavailable');
        }
        $this->validator->validate($arguments, $target->schema());

        return match ($name) {
            ProgressiveToolContributor::DISCOVER => $this->discover($authorized, $arguments),
            ProgressiveToolContributor::DESCRIBE => $this->describe($authorized, $arguments->wire_name),
            ProgressiveToolContributor::INVOKE => $this->invokeDeferred($context, $authorized, $arguments),
            default => $this->dispatch($context, $target, $arguments),
        };
    }

    /** @param array<string, ToolDescriptor> $authorized */
    private function discover(array $authorized, stdClass $arguments): ToolResult
    {
        $terms = preg_split('/[\s_]+/u', mb_strtolower(trim($arguments->query)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $matches = [];
        foreach ($authorized as $tool) {
            $module = str_contains($tool->name, '.') ? explode('.', $tool->name, 2)[0] : explode('_', $tool->name, 2)[0];
            if (isset($arguments->module) && $module !== $arguments->module) {
                continue;
            }
            $haystack = mb_strtolower(str_replace(['.', '_'], ' ', $tool->name).' '.$tool->description);
            foreach ($terms as $term) {
                if (!str_contains($haystack, $term)) {
                    continue 2;
                }
            }
            $matches[] = ['name' => $tool->wireName, 'description' => $tool->description];
            if (count($matches) === ($arguments->limit ?? 5)) {
                break;
            }
        }

        return new ToolResult((object) ['tools' => $matches]);
    }

    /** @param array<string, ToolDescriptor> $authorized */
    private function describe(array $authorized, string $name): ToolResult
    {
        return isset($authorized[$name])
            ? new ToolResult((object) $authorized[$name]->definition())
            : ToolResult::error('tool_unavailable');
    }

    /** @param array<string, ToolDescriptor> $authorized */
    private function invokeDeferred(McpCallContext $context, array $authorized, stdClass $arguments): ToolResult
    {
        $target = $authorized[$arguments->wire_name] ?? null;
        if ($target === null || str_starts_with($target->name, 'flex.') || str_starts_with($target->name, 'flex_')) {
            return ToolResult::error('tool_unavailable');
        }
        if (!hash_equals($target->contractHash, $arguments->contract_hash)) {
            throw new McpFailure('stale_contract_hash');
        }
        try {
            $decoded = json_decode($arguments->arguments, depth: 64, flags: JSON_THROW_ON_ERROR);
            $this->validator->assertSafeTree($decoded);
            $this->jcs->canonicalize($arguments->arguments, zeroFloat: true);
        } catch (InvalidArgumentException|JsonException) {
            throw new McpFailure('invalid_tool_arguments');
        }
        if (!$decoded instanceof stdClass) {
            throw new McpFailure('invalid_tool_arguments');
        }
        $this->validator->validate($decoded, $target->schema());

        return $this->dispatch($context, $target, $decoded);
    }

    private function dispatch(McpCallContext $context, ToolDescriptor $target, stdClass $arguments): ToolResult
    {
        $result = $this->invoker->invoke($context, $target, $arguments);

        return new ToolResult($this->validator->projectBoundaryFree($result->content), $result->isError, $result->inputRequired);
    }
}
