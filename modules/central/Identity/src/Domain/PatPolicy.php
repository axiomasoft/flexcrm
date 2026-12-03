<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Domain;

use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
final class PatPolicy
{
    public const DEFAULT_TTL = 86400;
    public const MAX_TTL = 7776000;

    public static function ttl(mixed $value = self::DEFAULT_TTL): int
    {
        if (!is_int($value) || $value < 1 || $value > self::MAX_TTL) {
            throw IdentityProblems::forCode('validation_failed', 422);
        }

        return $value;
    }

    /** @return list<string> */
    public static function abilities(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || $values === [] || count($values) > 64) {
            throw IdentityProblems::forCode('validation_failed', 422);
        }
        foreach ($values as $value) {
            if (!is_string($value) || preg_match('/\A[a-z][a-z0-9_.:-]{0,127}\z/', $value) !== 1) {
                throw IdentityProblems::forCode('validation_failed', 422);
            }
        }

        return array_values(array_unique($values));
    }
}
