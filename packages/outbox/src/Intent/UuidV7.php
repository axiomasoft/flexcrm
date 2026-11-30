<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Intent;

/**
 * Generates RFC 9562 UUIDv7 identifiers using Unix millisecond timestamps and CSPRNG entropy.
 */
final class UuidV7
{
    public static function generate(): string
    {
        $micro = microtime(false);
        [$subSec, $sec] = explode(' ', $micro);
        $ms = ((int) $sec) * 1000 + (int) floor(((float) $subSec) * 1000);

        $rand = random_bytes(10);
        $timeHex = str_pad(dechex($ms), 12, '0', STR_PAD_LEFT);
        $timeBytes = hex2bin(substr($timeHex, -12));
        if ($timeBytes === false) {
            $timeBytes = random_bytes(6);
        }

        $bytes = $timeBytes.$rand;
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }
}
