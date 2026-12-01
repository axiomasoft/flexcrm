<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Services;

use FlexCrm\Modules\McpHub\Contracts\ToolDescriptor;
use FlexCrm\Modules\McpHub\Contracts\ToolRiskClass;

final readonly class PromptCacheCompiler
{
    /** @param array<string, list<string>> $roleCohorts */
    public function __construct(private array $roleCohorts) {}

    /** @param array<string, ToolDescriptor> $authorized @return array<string, ToolDescriptor> */
    public function pinned(array $authorized, string $role): array
    {
        $meta = [
            ProgressiveToolContributor::DISCOVER, ProgressiveToolContributor::DESCRIBE, ProgressiveToolContributor::INVOKE,
        ];
        $cohort = $this->roleCohorts[$role] ?? $this->roleCohorts['default'] ?? [];
        $pinned = [];
        foreach ($meta as $name) {
            if (isset($authorized[$name])) {
                $pinned[$name] = $authorized[$name];
            }
        }
        foreach (array_slice(array_unique($cohort), 0, 5) as $name) {
            if (($authorized[$name]->risk ?? null) === ToolRiskClass::Read) {
                $pinned[$name] = $authorized[$name];
            }
        }
        ksort($pinned, SORT_STRING);

        return $pinned;
    }

    /** @param array<string, ToolDescriptor> $authorized @return list<array<string, mixed>> */
    public function definitions(array $authorized, string $role, bool $includeDeferred): array
    {
        $pinned = $this->pinned($authorized, $role);
        $tools = array_values(array_map(static fn (ToolDescriptor $tool): array => $tool->definition(), $pinned));
        if ($includeDeferred) {
            foreach (array_diff_key($authorized, $pinned) as $tool) {
                $tools[] = $tool->definition() + ['defer_loading' => true];
            }
        }

        return $tools;
    }

    /** @param list<array<string, mixed>> $messages @return list<array<string, mixed>> */
    public function appendHydration(array $messages, ToolDescriptor $tool, string $toolUseId): array
    {
        $messages[] = [
            'role' => 'user',
            'content' => [[
                'type' => 'tool_result',
                'tool_use_id' => $toolUseId,
                'content' => json_encode($tool->definition(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]],
        ];

        return $messages;
    }

    /**
     * @param list<array<string, mixed>> $tools
     * @param list<array<string, mixed>> $system
     * @param list<array<string, mixed>> $messages
     * @return array{tools: list<array<string, mixed>>, system: list<array<string, mixed>>, messages: list<array<string, mixed>>}
     */
    public function withCacheBreakpoints(array $tools, array $system, array $messages, ?int $firstHydration): array
    {
        $lastPinned = null;
        foreach ($tools as $index => &$tool) {
            unset($tool['cache_control']);
            if (($tool['defer_loading'] ?? false) !== true) {
                $lastPinned = $index;
            }
        }
        unset($tool);
        if ($lastPinned !== null) {
            $tools[$lastPinned]['cache_control'] = ['type' => 'ephemeral', 'ttl' => '1h'];
        }
        foreach (array_keys($system) as $index) {
            unset($system[$index]['cache_control']);
        }
        if ($system !== []) {
            $system[array_key_last($system)]['cache_control'] = ['type' => 'ephemeral', 'ttl' => '1h'];
        }
        foreach ($messages as $index => $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block => $value) {
                if (is_array($value)) {
                    unset($messages[$index]['content'][$block]['cache_control']);
                }
            }
        }
        $anchors = $firstHydration !== null ? [$firstHydration] : [];
        for ($index = count($messages) - 2; $index >= 0; --$index) {
            $blocks = $messages[$index]['content'] ?? [];
            if (is_array($blocks) && ($blocks[array_key_last($blocks)]['type'] ?? null) === 'tool_result') {
                $anchors[] = $index;
                break;
            }
        }
        foreach (array_unique($anchors) as $anchor) {
            $blocks = $messages[$anchor]['content'] ?? [];
            if (is_array($blocks) && $blocks !== []) {
                $messages[$anchor]['content'][array_key_last($blocks)]['cache_control'] = ['type' => 'ephemeral', 'ttl' => '5m'];
            }
        }

        return ['tools' => $tools, 'system' => $system, 'messages' => $messages];
    }
}
