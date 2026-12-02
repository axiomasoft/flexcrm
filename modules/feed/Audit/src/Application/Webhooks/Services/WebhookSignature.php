<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks\Services;

final class WebhookSignature
{
    private const string UUID_V7 = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    public static function sign(int $timestamp, string $deliveryId, string $body, string ...$secrets): string
    {
        if ($secrets === [] || $timestamp < 1 || preg_match(self::UUID_V7, $deliveryId) !== 1) {
            throw new \InvalidArgumentException('A webhook signature requires a timestamp, UUIDv7 delivery ID and secret.');
        }

        $bytes = "{$timestamp}.{$deliveryId}.{$body}";

        return 't='.$timestamp.',v1='.implode(',v1=', array_map(
            static fn (string $secret): string => hash_hmac('sha256', $bytes, $secret), $secrets,
        ));
    }

    public static function verify(int $now, string $timestamp, string $deliveryId, string $body, string $header,
        string ...$secrets): bool
    {
        if (preg_match(self::UUID_V7, $deliveryId) !== 1 || preg_match('/\A[1-9][0-9]{0,11}\z/', $timestamp) !== 1 || abs($now - (int) $timestamp) > 300
            || preg_match('/\At='.preg_quote($timestamp, '/').'(?:,v1=[a-f0-9]{64}){1,2}\z/', $header) !== 1) {
            return false;
        }
        $candidates = array_slice(explode(',', $header), 1);
        $verified = false;
        foreach ($secrets as $secret) {
            $expected = 'v1='.hash_hmac('sha256', "{$timestamp}.{$deliveryId}.{$body}", $secret);
            foreach ($candidates as $candidate) {
                $verified = hash_equals($expected, $candidate) || $verified;
            }
        }

        return $verified;
    }
}
