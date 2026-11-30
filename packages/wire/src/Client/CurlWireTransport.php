<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Client;

use Closure;
use CurlHandle;
use CurlShareHandle;
use CurlSharePersistentHandle;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use LogicException;

final class CurlWireTransport implements WireTransportInterface
{
    private CurlShareHandle|CurlSharePersistentHandle|null $share = null;

    /**
     * @param array<string, string> $origins Trusted cell-to-origin map.
     * @param Closure(string): (CurlHandle|false) $openHandle Host factory for a fresh cURL handle.
     * @param Closure(CurlHandle): (string|bool) $execute Host cURL executor.
     */
    public function __construct(
        private readonly array $origins,
        private readonly Closure $openHandle,
        private readonly Closure $execute,
    ) {}

    public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
    {
        $origin = $this->origins[$audienceCell] ?? '';
        if (preg_match('#\Ahttps?://(?:[A-Za-z0-9.-]+|\[[0-9a-fA-F:]+\])(?::[0-9]{1,5})?\z#', $origin) !== 1) {
            throw new LogicException('Missing or invalid configured Wire origin.');
        }

        if ($request->method === '') {
            throw new LogicException('Wire request method cannot be empty.');
        }

        $curl = ($this->openHandle)($origin.$request->path);
        if ($curl === false) {
            throw WireTransportException::unavailable();
        }

        $requestHeaders = [];
        foreach ($request->headers as $name => $values) {
            foreach ((array) $values as $value) {
                $requestHeaders[] = $name.': '.$value;
            }
        }

        $responseHeaders = [];
        $configured = curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_POSTFIELDS => $request->body,
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SHARE => $this->share ??= self::initShare(),
            CURLOPT_PROTOCOLS_STR => 'HTTP,HTTPS',
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_CONNECTTIMEOUT_MS => min(WireDeadlineBudget::CONNECT_TIMEOUT_MS, $timeoutMs),
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$responseHeaders): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $responseHeaders = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower($name)][] = trim($value);
                }

                return strlen($line);
            },
        ]);
        if (!$configured) {
            throw WireTransportException::unavailable();
        }

        $body = ($this->execute)($curl);
        if (!is_string($body)) {
            throw curl_errno($curl) === CURLE_OPERATION_TIMEDOUT
                ? WireTransportException::timeout() : WireTransportException::unavailable();
        }

        return new WireResponse((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $responseHeaders, $body);
    }

    private static function initShare(): CurlShareHandle|CurlSharePersistentHandle
    {
        $types = [CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_CONNECT];
        if (function_exists('curl_share_init_persistent')) {
            return curl_share_init_persistent($types);
        }

        // PHP 8.4 development runtime. Each transport still shares DNS and connections across calls.
        $share = curl_share_init();
        foreach ($types as $type) {
            if (!curl_share_setopt($share, CURLSHOPT_SHARE, $type)) {
                throw WireTransportException::unavailable();
            }
        }

        return $share;
    }
}
