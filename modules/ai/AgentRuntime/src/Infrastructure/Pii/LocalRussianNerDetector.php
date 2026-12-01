<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Pii;

use FlexCrm\Modules\AgentRuntime\Application\Ports\OfflinePiiDetector;
use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;
use FlexCrm\Modules\AgentRuntime\Domain\PiiMatch;
use JsonException;

final readonly class LocalRussianNerDetector implements OfflinePiiDetector
{
    public function __construct(private string $endpoint, private string $localHost) {}

    public function detect(#[\SensitiveParameter] string $text): array
    {
        $url = parse_url($this->endpoint);
        if ($this->localHost === '' || ($url['host'] ?? null) !== $this->localHost
            || !in_array($url['scheme'] ?? null, ['http', 'https'], true)
            || array_intersect(['user','pass','query','fragment'], array_keys($url)) !== []
            || strlen($text) > 262144 || !mb_check_encoding($text, 'UTF-8')) {
            throw new RuntimeFailure(503, 'offline_pii_detection_unavailable');
        }
        $curl = curl_init($this->endpoint);
        if ($curl === false) {
            throw new RuntimeFailure(503, 'offline_pii_detection_unavailable');
        }
        $body = '';
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['text' => $text, 'offset_unit' => 'utf8_byte'], JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT_MS => 500,
            CURLOPT_TIMEOUT_MS => 3000,
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 262144) {
                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);
        $success = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($success === false || $status !== 200) {
            throw new RuntimeFailure(503, 'offline_pii_detection_unavailable');
        }
        try {
            $result = json_decode($body, true, depth: 16, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeFailure(503, 'offline_pii_detection_unavailable');
        }
        if (!is_array($result['entities'] ?? null) || !array_is_list($result['entities'])) {
            throw new RuntimeFailure(503, 'offline_pii_detection_unavailable');
        }

        return array_map(fn (mixed $hit): PiiMatch => $this->span($hit, $text), $result['entities']);
    }

    private function span(#[\SensitiveParameter] mixed $hit, #[\SensitiveParameter] string $text): PiiMatch
    {
        if (!is_array($hit) || !is_int($hit['offset'] ?? null) || !is_int($hit['length'] ?? null)
            || $hit['offset'] < 0 || $hit['length'] < 1 || $hit['offset'] > strlen($text) - $hit['length']
            || !in_array($hit['category'] ?? null, ['PERSON','ADDRESS','PHONE','EMAIL','PASSPORT','SNILS','INN_FL','CARD','BANK_ACC_FL'], true)) {
            throw new RuntimeFailure(503, 'offline_pii_detection_unavailable');
        }
        $raw = substr($text, $hit['offset'], $hit['length']);
        $canonical = $hit['nominative'] ?? $raw;
        if (!is_string($canonical) || $canonical === '' || !mb_check_encoding($raw, 'UTF-8')) {
            throw new RuntimeFailure(503, 'offline_pii_detection_unavailable');
        }

        return new PiiMatch($hit['offset'], $hit['length'], $hit['category'], $canonical, $hit['case'] ?? null);
    }
}
