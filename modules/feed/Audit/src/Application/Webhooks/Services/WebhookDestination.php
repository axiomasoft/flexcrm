<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks\Services;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};

final class WebhookDestination
{
    public static function requirePublicHttps(mixed $url): string
    {
        $parts = is_string($url) && strlen($url) <= 2048 ? parse_url($url) : false;
        $host = $parts['host'] ?? '';
        if (($parts['scheme'] ?? null) !== 'https' || $host === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || ($parts['port'] ?? 443) !== 443 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.webhook_destination_forbidden', 'Webhook destination URL is forbidden.');
        }

        $ip = trim($host, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            $bytes = inet_pton($ip);
            $globalV6 = strlen($bytes) !== 16 || ((ord($bytes[0]) & 0xe0) === 0x20
                && !str_starts_with($bytes, "\x20\x02") && !str_starts_with($bytes, "\x20\x01\x00\x00"));
            if (!$globalV6 || $ip === '168.63.129.16'
                || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
                throw new DomainProblem(ProblemCategory::Validation, 'audit.webhook_destination_forbidden', 'Webhook destination IP is forbidden.');
            }

            return $url;
        }

        if (preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}\z/i', $host) !== 1
            || preg_match('/\.(?:localhost|local|internal|test|invalid|onion)\z/i', $host) === 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.webhook_destination_forbidden', 'Webhook destination host is forbidden.');
        }

        return $url;
    }
}
