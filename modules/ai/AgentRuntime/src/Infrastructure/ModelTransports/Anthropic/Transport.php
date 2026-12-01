<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports\Anthropic;

use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports\{ModelHttp, ProviderEndpoint};

final readonly class Transport
{
    public function __construct(private ModelHttp $http, private ProviderEndpoint $endpoint) {}

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function generate(#[\SensitiveParameter] array $payload, string $traceparent, int $deadline): array
    {
        if (!is_string($payload['model'] ?? null) || !str_starts_with($payload['model'], 'claude-')) {
            throw new RuntimeFailure(400, 'invalid_anthropic_deployment');
        }
        $payload['stream'] = false;
        $count = 0;
        $shortTtl = false;
        foreach ([$payload['tools'] ?? [], $payload['system'] ?? [], ...array_column($payload['messages'] ?? [], 'content')] as $blocks) {
            if (!is_array($blocks)) {
                continue;
            }
            foreach ($blocks as $block) {
                if (!is_array($block) || !array_key_exists('cache_control', $block)) {
                    continue;
                }
                $cache = $block['cache_control'];
                $ttl = is_array($cache) ? ($cache['ttl'] ?? '5m') : null;
                if (($block['defer_loading'] ?? false) !== false || ++$count > 4
                    || ($cache['type'] ?? null) !== 'ephemeral' || !in_array($ttl, ['5m', '1h'], true)
                    || ($shortTtl && $ttl === '1h')) {
                    throw new RuntimeFailure(400, 'invalid_prompt_cache_breakpoint');
                }
                $shortTtl = $shortTtl || $ttl === '5m';
            }
        }

        return $this->http->request('POST', $this->endpoint->origin.'/v1/messages', [
            'x-api-key' => $this->endpoint->key(),
            'anthropic-version' => '2023-06-01',
            'traceparent' => ProviderEndpoint::traceparent($traceparent),
            'Content-Type' => 'application/json',
        ], json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $deadline);
    }
}
