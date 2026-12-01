<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Services;

use FlexCrm\Modules\McpHub\Contracts\McpToolContributor;

final class ProgressiveToolContributor implements McpToolContributor
{
    public const string DISCOVER = 'flex_discover_tools';
    public const string DESCRIBE = 'flex_describe_tool';
    public const string INVOKE = 'flex_invoke_deferred';
    public const string CAPABILITY = 'ai.mcp.discover';

    public function descriptors(): iterable
    {
        $wireName = ['type' => 'string', 'pattern' => '^[a-z][a-z0-9]{1,15}_[a-z][a-z0-9_]{2,47}$'];
        yield $this->tool('flex.discover_tools', 'Find tools available to your active role and plan.', [
            'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 256],
            'module' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9]{1,15}$'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5, 'default' => 5],
        ], ['query']);
        yield $this->tool('flex.describe_tool', 'Load the schema and contract hash for an available tool.', [
            'wire_name' => $wireName,
        ], ['wire_name']);
        yield $this->tool('flex.invoke_deferred', 'Invoke an available hydrated tool with its current contract hash.', [
            'wire_name' => $wireName,
            'contract_hash' => ['type' => 'string', 'pattern' => '^sha-256:[a-f0-9]{64}$'],
            'arguments' => [
                'type' => 'string', 'maxLength' => 65536,
                'description' => 'JSON object encoded as text, validated against the hydrated input schema.',
            ],
        ], ['wire_name', 'contract_hash', 'arguments']);
    }

    private function tool(string $name, string $description, array $properties, array $required): \stdClass
    {
        return (object) [
            'name' => $name,
            'description' => $description,
            'risk_class' => $name === 'flex.invoke_deferred' ? 'mutate_reversible' : 'read',
            'required_permissions' => [self::CAPABILITY],
            'input_schema' => (object) [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => (object) array_map(static fn (array $property): object => (object) $property, $properties),
                'required' => $required,
            ],
        ];
    }
}
