<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports;

use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports\Anthropic\PromptCache;

final class ModelPayload
{
    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function encode(ModelDispatch $dispatch, #[\SensitiveParameter] array $input, int $limit): array
    {
        $messages = $input['messages'] ?? [];
        if (!is_array($messages) || !array_is_list($messages) || $messages === []) {
            throw new RuntimeFailure(400, 'invalid_model_messages');
        }
        $static = array_values(array_filter([$input['system'] ?? '', $input['policy'] ?? ''], static fn ($value) => $value !== ''));
        foreach ($static as $text) {
            if (!is_string($text)) {
                throw new RuntimeFailure(400, 'invalid_model_system');
            }
        }
        foreach ($messages as $index => $message) {
            if (!is_array($message) || !in_array($message['role'] ?? null, ['user', 'assistant'], true)
                || (!is_string($message['content'] ?? null) && !is_array($message['content'] ?? null))) {
                throw new RuntimeFailure(400, 'invalid_model_message');
            }
            $messages[$index] = ['role' => $message['role'], 'content' => $message['content']];
        }
        $context = $input['context_data'] ?? [];
        if ($context !== []) {
            $messages[] = ['role' => 'user', 'content' => json_encode(['context_data' => $context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
        }
        if ($dispatch->deployment === 'anthropic_native') {
            return $this->anthropic($dispatch->model, $limit, $static, $messages, $input);
        }
        foreach ($messages as $message) {
            if (!is_string($message['content'])) {
                throw new RuntimeFailure(400, 'model_capability_unavailable');
            }
        }
        if (($input['tools'] ?? []) !== [] || isset($input['output_schema'])) {
            throw new RuntimeFailure(400, 'model_capability_unavailable');
        }

        return $dispatch->operation === 'responses'
            ? ['model' => $dispatch->model, 'instructions' => implode("\n\n", $static), 'input' => $messages, 'max_output_tokens' => $limit]
            : ['model' => $dispatch->model, 'messages' => [...array_map(static fn ($text) => ['role' => 'system', 'content' => $text], $static), ...$messages],
                'max_tokens' => $limit];
    }

    private function anthropic(string $model, int $limit, array $static, array $messages, #[\SensitiveParameter] array $input): array
    {
        $system = array_map(static fn ($text) => ['type' => 'text', 'text' => $text], $static);
        $anthropic = [];
        foreach ($messages as $message) {
            $content = $message['content'];
            if (is_string($content)) {
                $content = [['type' => 'text', 'text' => $content]];
            }
            if (!array_is_list($content) || $content === []) {
                throw new RuntimeFailure(400, 'invalid_model_message');
            }
            foreach ($content as $block) {
                if (!is_array($block) || !in_array($block['type'] ?? null, ['text', 'tool_use', 'tool_result'], true)) {
                    throw new RuntimeFailure(400, 'invalid_model_message');
                }
            }
            $anthropic[] = ['role' => $message['role'], 'content' => $content];
        }
        $payload = ['model' => $model, 'max_tokens' => $limit, 'messages' => $anthropic];
        if ($system !== []) {
            $payload['system'] = $system;
        }
        if (($input['tools'] ?? []) !== []) {
            $payload['tools'] = $input['tools'];
        }
        if (isset($input['output_schema'])) {
            $payload['output_config'] = ['format' => ['type' => 'json_schema', 'schema' => $input['output_schema']]];
        }

        return (new PromptCache)->apply($payload);
    }
}
