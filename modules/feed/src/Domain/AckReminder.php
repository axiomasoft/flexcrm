<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Domain;

final class AckReminder
{
    public const array HOURS = [1 => 24, 2 => 72, 3 => 168];
    public const string TYPE = 'soc.ack_reminder';
    private const string NS_ACK_REMINDER = '9c557c91-35b8-5655-8bbb-ab362dc9032c';

    public static function sourceId(string $postId, int $count): string
    {
        $hash = sha1(hex2bin(str_replace('-', '', self::NS_ACK_REMINDER)).$postId.':rem:'.$count, true);
        $bytes = substr($hash, 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x50);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
