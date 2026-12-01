<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports;

final class ProviderReceipt
{
    /** @return array<string, mixed> */
    public function fromResponse(#[\SensitiveParameter] array $response, array $limits, bool $anthropic): array
    {
        $usage = $response['usage'] ?? [];
        $id = $response['job_id'] ?? $response['id'] ?? null;
        $prompt = $usage['prompt_tokens'] ?? $usage['input_tokens'] ?? null;
        $completion = $usage['completion_tokens'] ?? $usage['output_tokens'] ?? null;
        $reasoning = $usage['completion_tokens_details']['reasoning_tokens'] ?? $usage['output_tokens_details']['reasoning_tokens'] ?? 0;
        $cacheRead = $anthropic ? ($usage['cache_read_input_tokens'] ?? 0) : 0;
        $cacheWrite = $anthropic ? ($usage['cache_creation_input_tokens'] ?? 0) : 0;
        foreach ([$prompt, $completion, $reasoning, $cacheRead, $cacheWrite] as $tokens) {
            if (!is_int($tokens) || $tokens < 0 || $tokens > 100_000_000) {
                throw new UncertainProviderResponse('model_usage_unconfirmed');
            }
        }
        $totalPrompt = $prompt + $cacheRead + $cacheWrite;
        if (!is_string($id) || !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $id) || $totalPrompt > 100_000_000) {
            throw new UncertainProviderResponse('model_usage_unconfirmed');
        }
        // AgentHub's chat and result endpoints encode the same physical job with different prefixes.
        $id = preg_replace('/\A(?:chatcmpl-|resp_)(?=[0-9a-f-]{36}\z)/', '', $id);

        return [
            'physical_call_id' => $id,
            'prompt_tokens' => $totalPrompt,
            'completion_tokens' => $completion,
            'reasoning_tokens' => $reasoning,
            'overdraft' => $completion > $limits['max_output_tokens'] || $reasoning > $limits['max_reasoning_tokens'],
        ];
    }
}
