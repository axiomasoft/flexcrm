<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Storage;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use InvalidArgumentException;
use RuntimeException;
use Tenant\Exceptions\RecoveryUnsupported;
use Tenant\Exceptions\RetentionHistoryMissing;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;

final class S3RecoveryAnchor implements RecoveryAnchor
{
    /** @var array{generation: string, entries: array<string, array<string, mixed>>, etag: string}|null */
    private ?array $cached = null;

    public function __construct(private readonly S3ObjectStore $objects) {}

    /** Call only when commissioning a new independent anchor. */
    public function initialize(): string
    {
        $generation = bin2hex(random_bytes(16));
        $this->save($generation, [], 'If-None-Match', '*');

        return $generation;
    }

    public function generation(): string
    {
        return $this->read()['generation'];
    }

    public function entries(): array
    {
        return $this->read()['entries'];
    }

    public function remember(string $keyHash, array $original): void
    {
        $current = $this->read();
        if (preg_match('/\A[a-f0-9]{64}\z/', $keyHash) !== 1 || ($original['generation'] ?? null) !== $current['generation']) {
            throw new RecoveryUnsupported('Recovery generation or operation key does not match.');
        }

        $entries = $current['entries'];
        if (isset($entries[$keyHash])) {
            if (self::canonical($entries[$keyHash]) !== self::canonical($original)) {
                throw new RetentionHistoryMissing('Original recovery anchor entry differs.');
            }

            return;
        }

        $entries[$keyHash] = $original;
        $this->save($current['generation'], $entries, 'If-Match', $current['etag']);
    }

    public function advance(string $expectedGeneration): string
    {
        $current = $this->read();
        if ($current['generation'] !== $expectedGeneration) {
            throw new RecoveryUnsupported('Recovery generation does not match.');
        }

        $generation = bin2hex(random_bytes(16));
        $this->save($generation, $current['entries'], 'If-Match', $current['etag']);

        return $generation;
    }

    /** @return array{generation: string, entries: array<string, array<string, mixed>>, etag: string} */
    private function read(): array
    {
        // A conditional read revalidates the cache even when another process rotated the anchor.
        $response = $this->objects->get('anchor.json', $this->cached['etag'] ?? null);
        if ($response['status'] === 304 && $this->cached !== null) {
            return $this->cached;
        }

        $this->cached = null;
        $etag = $response['etag'];
        if ($response['status'] !== 200 || $etag === null || preg_match('/\A"[!#-~]+"\z/', $etag) !== 1) {
            throw new RecoveryUnsupported('Independent recovery anchor is unavailable.');
        }

        $json = (new JcsCanonicalizer())->canonicalize($response['body'], zeroFloat: true);
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $generation = $data['generation'] ?? null;
        $entries = $data['entries'] ?? null;
        if (!is_string($generation) || preg_match('/\A[a-f0-9]{32}\z/', $generation) !== 1 || !is_array($entries)) {
            throw new RecoveryUnsupported('Invalid recovery anchor.');
        }
        foreach ($entries as $key => $entry) {
            if (!is_string($key) || preg_match('/\A[a-f0-9]{64}\z/', $key) !== 1
                || !is_array($entry) || !is_string($entry['generation'] ?? null)
                || preg_match('/\A[a-f0-9]{32}\z/', $entry['generation']) !== 1) {
                throw new RecoveryUnsupported('Invalid recovery anchor entry.');
            }
        }

        return $this->cached = ['generation' => $generation, 'entries' => $entries, 'etag' => $etag];
    }

    /** @param array<string, array<string, mixed>> $entries */
    private function save(string $generation, array $entries, string $condition, string $tag): void
    {
        $body = self::canonical(['generation' => $generation, 'entries' => (object) $entries]);
        $this->cached = null;
        $status = $this->objects->put('anchor.json', $body, $condition, $tag);
        if ($status !== 200) {
            throw new RecoveryUnsupported('Conditional recovery anchor write failed (HTTP '.$status.').');
        }
    }

    /** @param array<string, mixed> $value */
    private static function canonical(array $value): string
    {
        return (new JcsCanonicalizer())->canonicalize(
            json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), zeroFloat: true,
        );
    }
}

/** @internal Path-style S3 transport shared by the two provisioning storage adapters. */
final readonly class S3ObjectStore
{
    private const int METADATA_LIMIT = 32 * 1024 * 1024;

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
     * @param list<string> $headers
     * @return array{status: int, etag: ?string, body: string}
     */
    private function request(
        string $method,
        string $key,
        array $headers,
        ?string $upload = null,
    ): array {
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
