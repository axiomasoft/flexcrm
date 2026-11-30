<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Domain;

final class Identifier
{
    public const UUID_V7 = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    public static function valid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID_V7, $value) === 1;
    }
}
