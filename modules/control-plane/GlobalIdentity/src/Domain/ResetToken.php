<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Domain;

use SensitiveParameter;

final class ResetToken
{
    public static function issue(string $requestId, #[SensitiveParameter] string $key): string
    {
        $payload = $requestId.'.'.bin2hex(random_bytes(16));

        return $payload.'.'.self::signature($payload, $key);
    }

    /** @param list<string> $keys */
    public static function authentic(#[SensitiveParameter] string $token, #[SensitiveParameter] array $keys): bool
    {
        if (preg_match('/\A([0-9a-f-]{36}\.[0-9a-f]{32})\.([A-Za-z0-9_-]{43})\z/', $token, $parts) !== 1) {
            return false;
        }
        foreach ($keys as $key) {
            if (hash_equals(self::signature($parts[1], $key), $parts[2])) {
                return true;
            }
        }

        return false;
    }

    private static function signature(string $payload, #[SensitiveParameter] string $key): string
    {
        $mac = hash_hmac('sha256', "flexcrm:idp:password-reset:v1\0".$payload, $key, true);

        return rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }
}
