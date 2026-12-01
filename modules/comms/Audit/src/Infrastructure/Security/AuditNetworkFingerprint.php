<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use FlexChassis\Runtime\FileSecrets;

final readonly class AuditNetworkFingerprint
{
    public function __construct(private FileSecrets $secrets) {}

    public function make(mixed $ip, mixed $agent): array
    {
        $values = array_filter([
            'ip_hash' => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? inet_pton($ip) : null,
            'user_agent_hash' => is_string($agent) && strlen($agent) <= 1024 ? $agent : null,
        ], static fn (mixed $value): bool => is_string($value) && $value !== '');
        if ($values === []) {
            return [];
        }
        $key = $this->secrets->key('network-hmac.json', 32);
        try {
            foreach ($values as $field => $value) {
                $values[$field] = $key['kid'].':'.hash_hmac('sha256', $field."\0".$value, $key['key']);
            }

            return $values;
        } finally {
            sodium_memzero($key['key']);
        }
    }
}
