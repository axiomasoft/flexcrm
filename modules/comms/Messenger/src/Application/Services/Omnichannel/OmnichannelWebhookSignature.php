<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services\Omnichannel;

final class OmnichannelWebhookSignature
{
    /** @param list<string> $keys Current and previous binary signing keys. */
    public static function valid(string $id, string $timestamp, string $body, string $signature, array $keys, int $now): bool
    {
        if (preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $id) !== 1 || preg_match('/\A[0-9]{10}\z/', $timestamp) !== 1
            || abs($now - (int) $timestamp) > 300 || strlen($signature) > 512) {
            return false;
        }
        foreach ($keys as $key) {
            $expected = 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));
            foreach (explode(' ', $signature) as $candidate) {
                if (hash_equals($expected, $candidate)) {
                    return true;
                }
            }
        }

        return false;
    }
}
