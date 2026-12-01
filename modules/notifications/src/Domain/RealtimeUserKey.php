<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Domain;

use InvalidArgumentException;

final class RealtimeUserKey
{
    private const string ACTOR = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';

    public static function make(string $account, string $actor, string $session): string
    {
        $key = str_replace('-', '', $account).':'.$actor.':'.$session;
        if (self::parse($key) === null) {
            throw new InvalidArgumentException('Malformed realtime user identity.');
        }

        return $key;
    }

    /** @return array{string, string, string}|null */
    public static function parse(string $key): ?array
    {
        return preg_match('/\A([0-9a-f]{32}):('.self::ACTOR.'):([A-Za-z0-9_-]{1,80})\z/', $key, $parts)
            ? [$parts[1], $parts[2], $parts[3]] : null;
    }

    public static function validSocket(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9]{1,20}\.[0-9]{1,20}\z/', $id) === 1;
    }
}
