<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Requests;

use FlexCrm\Modules\AccessControl\Application\Validation\AccessCheckValidator;

final class AccessCheckInput
{
    public static function check(array $input, bool $batch = false): array
    {
        return AccessCheckValidator::check($input, $batch);
    }

    public static function batch(array $payload): array
    {
        return AccessCheckValidator::batch($payload);
    }

    /** @return array{string, string} */
    public static function snapshot(array $input): array
    {
        return AccessCheckValidator::snapshot($input);
    }

    public static function keys(array $input, array $required, array $optional = []): void
    {
        AccessCheckValidator::keys($input, $required, $optional);
    }

    public static function field(mixed $name): string
    {
        return AccessCheckValidator::field($name);
    }
}
