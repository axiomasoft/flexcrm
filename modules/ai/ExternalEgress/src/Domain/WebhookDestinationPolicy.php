<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Domain;

use InvalidArgumentException;
use Symfony\Component\HttpFoundation\IpUtils;

final class WebhookDestinationPolicy
{
    public function host(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if ($parts === false || ($parts['scheme'] ?? null) !== 'https' || ($parts['port'] ?? 443) !== 443
            || (!str_contains($host, '.') && !str_contains($host, ':'))
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || strlen($url) > 8192 || preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, '\\')) {
            throw new InvalidArgumentException('Webhook destinations require HTTPS on port 443.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $this->assertPublic($host);
        }
        return $host;
    }

    public function assertPublic(string $address): void
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false
            || IpUtils::checkIp($address, ['100.64.0.0/10', '168.63.129.16/32', '224.0.0.0/4',
                '::/96', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '2001::/23', '2002::/16', 'ff00::/8'])) {
            throw new InvalidArgumentException('Destination resolves to a prohibited address.');
        }
    }
}
