<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Requests;

use FlexCrm\Modules\AccessControl\Application\Validation\AccessCheckValidator;
use FlexCrm\Modules\AccessControl\Infrastructure\Http\AccessCommandFactory;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use Illuminate\Http\Request;

final class AccessRequestReader
{
    public const string UUID_V7 = AccessCheckValidator::UUID_V7;

    public static function id(mixed $id): string
    {
        return AccessCheckValidator::uuidV7($id);
    }

    public static function body(Request $request): string
    {
        return AccessCommandFactory::canonicalizeJsonBody($request->getContent());
    }

    public static function key(Request $request): string
    {
        $headers = $request->headers->all('Idempotency-Key');
        if (count($headers) !== 1 || preg_match('/\A[!-~]{1,96}\z/', $headers[0]) !== 1 || str_contains($headers[0], ',')) {
            throw new HttpProblemException('invalid_idempotency_key', 400);
        }

        return $headers[0];
    }

    public static function limit(Request $request, int $default = 25, int $max = 100): int
    {
        $input = $request->query->all()['limit'] ?? (string) $default;
        if ((!is_string($input) && !is_int($input)) || preg_match('/\A[1-9][0-9]{0,2}\z/', (string) $input) !== 1 || (int) $input > $max) {
            throw new HttpProblemException('validation_failed', 422);
        }

        return (int) $input;
    }
}
