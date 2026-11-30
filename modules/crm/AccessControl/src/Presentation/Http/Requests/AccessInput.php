<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Requests;

use Illuminate\Http\Request;

final class AccessInput
{
    public static function check(array $input, bool $batch = false): array
    {
        return AccessCheckInput::check($input, $batch);
    }

    public static function batch(array $payload): array
    {
        return AccessCheckInput::batch($payload);
    }

    /** @return array{string, string} */
    public static function snapshot(array $input): array
    {
        return AccessCheckInput::snapshot($input);
    }

    public static function mutation(Request $request, string $operation): array
    {
        return RoleMutationInput::parse($request, $operation);
    }

    public static function keys(array $input, array $required, array $optional = []): void
    {
        AccessCheckInput::keys($input, $required, $optional);
    }

    public static function field(mixed $name): string
    {
        return AccessCheckInput::field($name);
    }
}
