<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Domain;

use InvalidArgumentException;

final class PermissionKeyValidator
{
    public static function isValid(mixed $key): bool
    {
        return is_string($key) && strlen($key) <= 160
            && preg_match('/\A[a-z][a-z0-9_]*(\.[a-z0-9_]+){1,4}\z/', $key) === 1;
    }

    public static function assertValid(mixed $key): void
    {
        if (!self::isValid($key)) {
            throw new InvalidArgumentException('Expected a concrete access permission key.');
        }
    }
}
