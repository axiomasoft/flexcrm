<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports;

use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;

final readonly class ProviderEndpoint
{
    public string $origin;

    public function __construct(string $url, private string $keyFile, bool $useProxyma, bool $internalHttp = false)
    {
        $parts = parse_url($url);
        if ($useProxyma || !is_array($parts) || !isset($parts['host'])
            || array_diff(array_keys($parts), ['scheme', 'host', 'port', 'path']) !== []
            || !in_array($parts['path'] ?? '', ['', '/', '/v1', '/v1/'], true)
            || (($parts['scheme'] ?? null) !== 'https'
                && !($internalHttp && ($parts['scheme'] ?? null) === 'http' && $parts['host'] === 'agent-hub'))) {
            throw new RuntimeFailure(503, 'invalid_model_endpoint');
        }
        $this->origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    public function key(): string
    {
        $key = @file_get_contents($this->keyFile);
        if ($key === false || !preg_match('/\A[A-Za-z0-9_.-]+\z/', rtrim($key, "\r\n"))) {
            throw new RuntimeFailure(503, 'model_credential_unavailable');
        }

        return rtrim($key, "\r\n");
    }

    public static function traceparent(string $value): string
    {
        if (!preg_match('/\A00-(?!0{32}-)[0-9a-f]{32}-(?!0{16}-)[0-9a-f]{16}-[0-9a-f]{2}\z/', $value)) {
            throw new RuntimeFailure(400, 'invalid_model_traceparent');
        }

        return $value;
    }
}
