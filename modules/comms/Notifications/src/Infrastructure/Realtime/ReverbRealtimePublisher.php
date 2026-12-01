<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Realtime;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Contracts\RealtimePublisherPort;
use FlexCrm\Modules\Notifications\Domain\RealtimeRejected;
use FlexCrm\Modules\Notifications\Domain\RealtimeUserKey;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use RuntimeException;

final class ReverbRealtimePublisher implements RealtimePublisherPort
{
    private int $failures = 0;
    private int $probeAfter = 0;

    public function __construct(
        private readonly Factory $http,
        private readonly ReverbCredentials $credentials,
        private readonly RealtimeChannelNames $names,
        private readonly ConnectionHygiene $hygiene,
    ) {}

    public function publish(array $channels, string $event, array $metadata): void
    {
        foreach ($channels as $channel) {
            if ($this->names->parse($channel) === null) {
                throw new InvalidArgumentException('Invalid Reverb destination.');
            }
        }
        foreach (array_chunk($channels, 100) as $chunk) {
            $this->post('/events', [
                'name' => $event, 'channels' => $chunk,
                'data' => json_encode((object) $metadata, JSON_THROW_ON_ERROR),
            ]);
        }
    }

    public function terminate(string $userKey): void
    {
        if (RealtimeUserKey::parse($userKey) === null) {
            throw new InvalidArgumentException('Invalid Reverb user key.');
        }
        // All characters in the validated key are legal in a URI path segment.
        $this->post('/users/'.$userKey.'/terminate_connections', []);
    }

    public function probe(): void
    {
        $this->request('GET', '/channels', []);
    }

    private function post(string $resource, array $payload): void
    {
        $this->request('POST', $resource, $payload);
    }

    private function request(string $method, string $resource, array $payload): void
    {
        $this->hygiene->assertIdle();
        if (hrtime(true) < $this->probeAfter) {
            throw new RuntimeException('Reverb circuit is open.');
        }
        [$key, $secret, $app, $options] = $this->credentials->read();
        $path = '/apps/'.$app.$resource;
        $body = json_encode((object) $payload, JSON_THROW_ON_ERROR);
        $query = ['auth_key' => $key, 'auth_timestamp' => time(), 'auth_version' => '1.0'];
        if ($method === 'POST') {
            $query['body_md5'] = md5($body);
        }
        ksort($query);
        $canonicalQuery = implode('&', array_map(
            static fn (string $param, string|int $value): string => "{$param}={$value}",
            array_keys($query),
            $query,
        ));
        $query['auth_signature'] = hash_hmac('sha256', "{$method}\n{$path}\n{$canonicalQuery}", $secret);
        $url = sprintf('%s://%s:%d%s?%s', $options['scheme'], $options['host'], $options['port'], $path,
            http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        try {
            $request = $this->http->connectTimeout(0.5)->timeout(2)->withoutRedirecting();
            $response = $method === 'GET' ? $request->get($url) : $request->withBody($body, 'application/json')->post($url);
        } catch (ConnectionException) {
            $this->failed();
            throw new RuntimeException('Reverb did not acknowledge the request.');
        }
        if ($response->serverError() || $response->status() === 429) {
            $this->failed();
            throw new RuntimeException('Reverb is temporarily unavailable.');
        }
        $this->failures = 0;
        $this->probeAfter = 0;
        if (!$response->successful()) {
            throw new RealtimeRejected('Reverb rejected the request.');
        }
    }

    private function failed(): void
    {
        if (++$this->failures >= 5) {
            $this->probeAfter = hrtime(true) + 15_000_000_000;
        }
    }
}
