<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports\Anthropic;

final class PromptCache
{
    private const HOUR = ['type' => 'ephemeral', 'ttl' => '1h'];
    private const FIVE_MINUTES = ['type' => 'ephemeral', 'ttl' => '5m'];

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function apply(#[\SensitiveParameter] array $payload): array
    {
        foreach (array_reverse($payload['tools'] ?? [], true) as $index => $tool) {
            if (($tool['defer_loading'] ?? false) !== true) {
                $payload['tools'][$index]['cache_control'] ??= self::HOUR;
                break;
            }
        }
        if (($payload['system'] ?? []) !== []) {
            $index = array_key_last($payload['system']);
            $payload['system'][$index]['cache_control'] ??= self::HOUR;
        }
        $lastCompleted = count($payload['messages']) - 2;
        if ($lastCompleted < 0) {
            return $payload;
        }
        // The first completed tool result remains at the same position as history grows.
        $firstResult = null;
        $lastResult = null;
        for ($message = 0; $message <= $lastCompleted; $message++) {
            foreach ($payload['messages'][$message]['content'] as $index => $block) {
                if (($block['type'] ?? null) === 'tool_result') {
                    $firstResult ??= [$message, $index];
                    $lastResult = [$message, $index];
                }
            }
        }
        $lastBlock = array_key_last($payload['messages'][$lastCompleted]['content']);
        $anchors = array_filter([$firstResult, ($lastResult !== null && $lastResult[0] === $lastCompleted) ? $lastResult : [$lastCompleted, $lastBlock]]);
        foreach ($anchors as [$message, $index]) {
            $payload['messages'][$message]['content'][$index]['cache_control'] ??= self::FIVE_MINUTES;
        }

        return $payload;
    }
}
