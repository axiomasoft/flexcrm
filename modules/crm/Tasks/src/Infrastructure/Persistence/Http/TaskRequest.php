<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\WireError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;

final class TaskRequest
{
    /** @param array<string, list<string>> $rules @return array<string, mixed> */
    public static function input(Request $request, array $rules): array
    {
        $raw = $request->getContent();
        if (strlen($raw) > 32768 || ($raw !== '' && !str_starts_with(ltrim($raw), '{'))) {
            throw self::invalid();
        }
        try {
            $canonical = (new JcsCanonicalizer())->canonicalize($raw === '' ? '{}' : $raw, zeroFloat: true);
            $input = json_decode($canonical, true, 32, JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException|JsonException|WireError) {
            throw self::invalid();
        }
        $validator = Validator::make($input, $rules);
        if (array_diff_key($input, $rules) !== [] || $validator->fails()) {
            throw self::invalid();
        }
        $fields = $validator->validated();
        foreach (array_keys($fields) as $field) {
            if (str_ends_with($field, '_id') && isset($fields[$field]) && is_string($fields[$field])) {
                $fields[$field] = strtolower($fields[$field]);
            }
        }

        return $fields;
    }

    public static function after(Request $request): ?string
    {
        $after = $request->query('after');
        if ($after !== null && (!is_string($after) || !Str::isUuid($after))) {
            throw self::invalid();
        }

        return $after === null ? null : strtolower($after);
    }

    /** @param array<mixed> $data */
    public static function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => $data], $status, ['Cache-Control' => 'no-store']);
    }

    public static function invalid(): WireError
    {
        return new WireError('validation_failed', 422, 'Invalid task input.');
    }
}
