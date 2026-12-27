<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use Closure;
use SensitiveParameter;

/**
 * Production curl-based egress transport for `ProxymaSiblingGateway` (`C74-FIX-BLK-01`).
 *
 * - Fails closed (`503 proxyma.unconfigured`) when `baseUrl` is empty so the gateway
 *   preserves the existing pair with zero fabricated data and zero effects.
 * - Disables redirects (`CURLOPT_FOLLOWLOCATION = false`) and enforces TLS certificate
 *   verification (`CURLOPT_SSL_VERIFYPEER = true`, `CURLOPT_SSL_VERIFYHOST = 2`).
 * - Supports mTLS client cert/key and custom CA bundle for Proxyma sibling egress.
 */
final readonly class ProxymaCurlTransport
{
    private const int DEFAULT_CONNECT_TIMEOUT_MS = 1000;

    public function __construct(
        private string $baseUrl,
        private ?string $clientCertPath = null,
        private ?string $clientKeyPath = null,
        private ?string $caBundlePath = null,
        private int $connectTimeoutMs = self::DEFAULT_CONNECT_TIMEOUT_MS,
        #[SensitiveParameter]
        private ?string $clientKeyPassphrase = null,
    ) {}

    /**
     * @param array<string, mixed> $config
     * @return Closure(array<string, mixed>): array<string, mixed>
     */
    public static function fromConfig(array $config): Closure
    {
        $baseUrl = is_string($config['base_url'] ?? null) ? trim($config['base_url']) : '';
        $clientCert = self::nullableTrimmedString($config['client_cert'] ?? null);
        $clientKey = self::nullableTrimmedString($config['client_key'] ?? null);
        $caBundle = self::nullableTrimmedString($config['ca_bundle'] ?? null);
        $keyPass = self::nullableTrimmedString($config['client_key_passphrase'] ?? null);
        $connectTimeout = is_int($config['connect_timeout_ms'] ?? null) && $config['connect_timeout_ms'] > 0
            ? $config['connect_timeout_ms']
            : self::DEFAULT_CONNECT_TIMEOUT_MS;

        $transport = new self(
            baseUrl: $baseUrl,
            clientCertPath: $clientCert,
            clientKeyPath: $clientKey,
            caBundlePath: $caBundle,
            connectTimeoutMs: $connectTimeout,
            clientKeyPassphrase: $keyPass,
        );

        return $transport->__invoke(...);
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function __invoke(array $request): array
    {
        $base = rtrim(trim($this->baseUrl), '/');
        if ($base === '') {
            return [
                'status' => 503,
                'body' => ['error_code' => 'proxyma.unconfigured'],
            ];
        }

        $parsed = parse_url($base);
        $scheme = is_array($parsed) && is_string($parsed['scheme'] ?? null) ? strtolower($parsed['scheme']) : '';
        $host = is_array($parsed) && is_string($parsed['host'] ?? null) ? strtolower($parsed['host']) : '';
        $isLoopback = in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
        if ($host === '' || ($scheme !== 'https' && ! ($scheme === 'http' && $isLoopback))) {
            return [
                'status' => 503,
                'body' => ['error_code' => 'proxyma.invalid_base_url'],
            ];
        }

        $path = is_string($request['path'] ?? null) ? $request['path'] : '';
        if ($path === '' || ! str_starts_with($path, '/') || preg_match('/[\r\n\0]/', $path) === 1) {
            return [
                'status' => 503,
                'body' => ['error_code' => 'proxyma.invalid_path'],
            ];
        }

        $method = strtoupper(is_string($request['method'] ?? null) ? trim($request['method']) : 'GET');
        $timeoutMs = is_int($request['timeout_ms'] ?? null) && $request['timeout_ms'] > 0
            ? $request['timeout_ms']
            : ProxymaSiblingGateway::DEFAULT_MAX_TIMEOUT_MS;
        $connectTimeoutMs = max(1, min($timeoutMs, $this->connectTimeoutMs));

        $headerLines = [];
        $headers = is_array($request['headers'] ?? null) ? $request['headers'] : [];
        foreach ($headers as $name => $value) {
            if (! is_string($name) || ! is_string($value)) {
                continue;
            }
            if (preg_match('/[\r\n\0]/', $name) === 1 || preg_match('/[\r\n\0]/', $value) === 1) {
                return [
                    'status' => 503,
                    'body' => ['error_code' => 'proxyma.invalid_header'],
                ];
            }
            $headerLines[] = $name.': '.$value;
        }

        $ch = curl_init($base.$path);
        if ($ch === false) {
            return [
                'status' => 503,
                'body' => ['error_code' => 'proxyma.transport_init_failed'],
            ];
        }

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_TIMEOUT_MS, $timeoutMs);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, $connectTimeoutMs);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headerLines);

        if (is_string($request['body'] ?? null) && $request['body'] !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $request['body']);
        }
        if ($this->clientCertPath !== null) {
            curl_setopt($ch, CURLOPT_SSLCERT, $this->clientCertPath);
        }
        if ($this->clientKeyPath !== null) {
            curl_setopt($ch, CURLOPT_SSLKEY, $this->clientKeyPath);
        }
        if ($this->clientKeyPassphrase !== null) {
            curl_setopt($ch, CURLOPT_KEYPASSWD, $this->clientKeyPassphrase);
        }
        if ($this->caBundlePath !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $this->caBundlePath);
        }

        $rawBody = curl_exec($ch);
        $errno = curl_errno($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        if ($rawBody === false) {
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                return [
                    'status' => 504,
                    'timed_out' => true,
                    'body' => ['error_code' => 'proxyma.upstream_timeout'],
                ];
            }

            return [
                'status' => 503,
                'body' => ['error_code' => 'proxyma.transport_error'],
            ];
        }

        return [
            'status' => $httpCode,
            'body' => is_string($rawBody) ? $rawBody : '',
        ];
    }

    private static function nullableTrimmedString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
