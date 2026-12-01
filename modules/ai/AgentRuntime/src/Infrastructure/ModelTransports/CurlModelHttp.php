<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports;

use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\ReceiptStorage;
use JsonException;

final readonly class CurlModelHttp implements ModelHttp
{
    public function __construct(private ReceiptStorage $receipts) {}

    public function request(string $method, string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] ?string $body, int $deadline): array
    {
        $this->receipts->assertOutsideTransaction();
        $remaining = (int) floor(($deadline - hrtime(true)) / 1_000_000);
        if ($remaining < 1) {
            throw new UncertainProviderResponse('model_deadline_exceeded');
        }
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeFailure(503, 'model_transport_unavailable');
        }
        $response = '';
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => array_map(static fn ($key, $value) => $key.': '.$value, array_keys($headers), $headers),
            CURLOPT_TIMEOUT_MS => $remaining,
            CURLOPT_CONNECTTIMEOUT_MS => min(500, $remaining),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS_STR => 'http,https',
            CURLOPT_PROXY => '',
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > 4_194_304) {
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if (!curl_setopt_array($curl, $options)) {
            throw new RuntimeFailure(503, 'model_transport_unavailable');
        }
        $sent = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($sent === false || in_array($status, [408, 502, 503, 504], true)) {
            throw new UncertainProviderResponse('model_outcome_unknown');
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeFailure($status === 404 ? 404 : 503, 'model_provider_rejected');
        }
        try {
            $data = json_decode($response, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new UncertainProviderResponse('model_outcome_unknown');
        }

        return is_array($data) && !array_is_list($data) ? $data : throw new UncertainProviderResponse('model_outcome_unknown');
    }
}
