<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Omnichannel;

use Closure;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};

final class PublicHttpsDestination
{
    /** @param Closure(string): list<string> $resolve @return array{string, ?string} URL and CURLOPT_RESOLVE entry. */
    public static function pin(string $url, Closure $resolve): array
    {
        $parts = parse_url($url);
        $host = $parts === false ? '' : ($parts['host'] ?? '');
        if ($parts === false || ($parts['scheme'] ?? null) !== 'https' || $host === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || ($parts['port'] ?? 443) !== 443 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            throw self::blocked();
        }
        $ip = trim($host, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            if (!self::publicAddress($ip)) {
                throw self::blocked();
            }

            return [$url, null];
        }
        // Reject alternate numeric IP forms and IDN/percent-encoded authorities.
        if (preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}\z/i', $host) !== 1) {
            throw self::blocked();
        }
        $addresses = $resolve($host);
        if ($addresses === [] || array_filter($addresses, self::publicAddress(...)) !== $addresses) {
            throw self::blocked();
        }
        $ip = $addresses[0];

        return [$url, $host.':443:'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)];
    }

    private static function publicAddress(string $ip): bool
    {
        if ($ip === '168.63.129.16' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        if (!str_contains($ip, ':')) {
            return true;
        }

        $packed = inet_pton($ip);
        // Only global-unicast IPv6. Mapped, NAT64, ULA and link-local never reach cURL.
        return $packed !== false && (ord($packed[0]) & 0xe0) === 0x20
            && !str_starts_with($packed, "\x20\x02") && !str_starts_with($packed, "\x20\x01\x00\x00");
    }

    private static function blocked(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Validation, 'messenger.omnichannel_destination_forbidden', 'Omnichannel destination URL is forbidden.', legacyCode: 'omnichannel_destination_forbidden');
    }
}
