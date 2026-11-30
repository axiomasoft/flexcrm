<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Storage;

use FlexChassis\Runtime\ConnectionHygiene;
use InvalidArgumentException;
use RuntimeException;

/** @internal Path-style S3 transport shared by the provisioning storage adapters. */
final readonly class S3ObjectStore
{
    private const int METADATA_LIMIT = 32 * 1024 * 1024;
    private const int REQUEST_TIMEOUT_SECONDS = 300;

    /** @param array<string, mixed> $config */
    public function __construct(
        #[\SensitiveParameter] private array $config,
        private ConnectionHygiene $connections,
        bool $allowHttp = false,
    ) {
        $endpoint = parse_url($this->setting('endpoint'));
        if (!is_array($endpoint) || !isset($endpoint['host']) || ($endpoint['path'] ?? '/') !== '/'
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($endpoint)) !== []
            || !in_array($endpoint['scheme'] ?? null, $allowHttp ? ['http', 'https'] : ['https'], true)) {
            throw new InvalidArgumentException('S3 requires an explicit endpoint without path or credentials.');
        }

        foreach ([
            'region' => '/\A[a-z0-9-]+\z/',
            'bucket' => '/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/',
            'prefix' => '/\A[a-zA-Z0-9_-]+(?:\/[a-zA-Z0-9_-]+)*\z/',
            'access_key' => '/\A[a-zA-Z0-9_-]+\z/',
            'secret_key' => '/\A[^\x00-\x20\x7f]+\z/',
        ] as $key => $pattern) {
            if (preg_match($pattern, $this->setting($key)) !== 1) {
                throw new InvalidArgumentException('Invalid S3 setting '.$key.'.');
            }
        }
    }

    public function refuseInsideTransaction(): void
    {
        $this->connections->assertIdle();
    }

    /** @return array{status: int, etag: ?string, body: string} */
    public function get(string $key, ?string $etag = null): array
    {
        $headers = ['Cache-Control: no-cache'];
        if ($etag !== null) {
            $headers[] = 'If-None-Match: '.$etag;
        }

        return $this->request('GET', $key, $headers);
    }

    public function put(string $key, string $body, string $condition = 'If-None-Match', string $tag = '*'): int
    {
        if (strlen($body) > self::METADATA_LIMIT) {
            throw new RuntimeException('S3 metadata exceeds the supported size.');
        }

        return $this->request('PUT', $key, [$condition.': '.$tag], $body)['status'];
    }

    /**
     * @param  list<string>  $headers
     * @return array{status: int, etag: ?string, body: string}
     */
    private function request(string $method, string $key, array $headers, ?string $upload = null): array
    {
        $this->refuseInsideTransaction();
        $path = $this->setting('bucket').'/'.$this->setting('prefix').'/'.$key;
        $url = rtrim($this->setting('endpoint'), '/').'/'.implode('/', array_map(rawurlencode(...), explode('/', $path)));
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('Could not start S3 request.');
        }

        $headers[] = 'x-amz-content-sha256: '.hash('sha256', $upload ?? '');
        $etag = null;
        $body = '';
        $options = [
            CURLOPT_AWS_SIGV4 => 'aws:amz:'.$this->setting('region').':s3',
            CURLOPT_USERNAME => $this->setting('access_key'),
            CURLOPT_PASSWORD => $this->setting('secret_key'),
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NETRC => CURL_NETRC_IGNORED,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => self::REQUEST_TIMEOUT_SECONDS,
            CURLOPT_LOW_SPEED_LIMIT => 1024,
            CURLOPT_LOW_SPEED_TIME => 60,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$etag): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $etag = null;
                } elseif (strncasecmp($line, 'ETag:', 5) === 0) {
                    $etag = trim(substr($line, 5));
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::METADATA_LIMIT) {
                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ];
        if ($upload !== null) {
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/octet-stream';
            $options[CURLOPT_POSTFIELDS] = $upload;
        }

        if (!curl_setopt_array($handle, $options) || curl_exec($handle) === false) {
            throw new RuntimeException('S3 transport failed (cURL '.curl_errno($handle).').');
        }

        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'etag' => $etag, 'body' => $body];
    }

    private function setting(string $key): string
    {
        $value = $this->config[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException('Missing S3 setting '.$key.'.');
        }

        return $value;
    }
}
