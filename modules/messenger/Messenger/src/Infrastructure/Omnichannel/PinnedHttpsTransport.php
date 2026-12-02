<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Omnichannel;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\ConnectionHygiene;

final readonly class PinnedHttpsTransport
{
    public function __construct(private ConnectionHygiene $hygiene) {}

    public function post(string $url, string $body): int
    {
        $this->hygiene->assertIdle();
        [$destination, $pin] = PublicHttpsDestination::pin($url, $this->addresses(...));
        $curl = curl_init($destination);
        if ($curl === false || !curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_WRITEFUNCTION => static fn ($handle, string $chunk): int => strlen($chunk),
            CURLOPT_PROTOCOLS_STR => 'HTTPS',
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RESOLVE => $pin === null ? [] : [$pin],
            CURLOPT_CONNECTTIMEOUT_MS => 1000,
            CURLOPT_TIMEOUT_MS => 5000,
        ]) || curl_exec($curl) === false) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.omnichannel_delivery_uncertain', 'Omnichannel delivery outcome is uncertain.', legacyCode: 'omnichannel_delivery_uncertain');
        }

        return (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    }

    /** @return list<string> */
    private function addresses(string $host): array
    {
        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        if ($records === false) {
            return [];
        }

        return array_values(array_filter(array_map(static fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null, $records)));
    }
}
