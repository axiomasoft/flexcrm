<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\AgentHub;

use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireDeadlineClass;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use RuntimeException;

final readonly class AgentHubSmetaClient
{
    public function __construct(private Factory $http) {}

    /**
     * Submit trusted snapshot bytes to the provisioned AgentHub regional
     * preset. AgentHub owns the network-isolated ingest sandbox.
     */
    public function submit(string $tenantToken, string $effectKey, string $traceparent, WireDeadlineBudget $deadline,
        string $name, string $contents): array
    {
        if (!preg_match('/\A[a-zA-Z0-9_.-]{1,110}\.(?:xlsx|gge)\z/i', $name) || $contents === ''
            || strlen($contents) > 52_428_800 || $tenantToken === '' || $effectKey === '') {
            throw new InvalidArgumentException('Invalid AgentHub estimate input.');
        }
        return $this->request($tenantToken, $traceparent, $deadline)->withHeaders(['Idempotency-Key' => $effectKey])
            ->attach('files[]', $contents, $name)->post('/v1/documents/analyze', [
                'preset' => '421pr_2026', 'execution_mode' => 'async',
            ])->throw()->json();
    }

    public function result(string $tenantToken, string $jobId, string $traceparent, WireDeadlineBudget $deadline): ?array
    {
        if (!preg_match('/\A[0-9a-f-]{36}\z/', $jobId)) {
            throw new InvalidArgumentException('Invalid AgentHub job identifier.');
        }
        $response = $this->request($tenantToken, $traceparent, $deadline)->get('/v1/jobs/'.$jobId.'/result');
        return $response->status() === 409 ? null : $response->throw()->json();
    }

    private function request(string $token, string $traceparent, WireDeadlineBudget $deadline): \Illuminate\Http\Client\PendingRequest
    {
        $endpoint = config('agentools.transports.agenthub.endpoint');
        if (!is_string($endpoint) || !str_starts_with($endpoint, 'https://') || $token === '') {
            throw new RuntimeException('AgentHub analysis is unavailable.');
        }
        $milliseconds = $deadline->outboundMs(WireDeadlineClass::Standard);
        return $this->http->baseUrl(rtrim($endpoint, '/'))->acceptJson()->withToken($token)
            ->withHeaders(['traceparent' => $traceparent])->withOptions([
                'allow_redirects' => false,
                'timeout' => $milliseconds / 1000,
                'connect_timeout' => min($milliseconds, 1000) / 1000,
            ]);
    }
}
