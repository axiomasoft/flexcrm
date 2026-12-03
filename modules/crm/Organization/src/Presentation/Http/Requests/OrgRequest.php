<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Requests;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use JsonException;

final class OrgRequest
{
    public const string UUID = 'regex:'.WireContext::UUID_V7;

    public static function id(mixed $id): string
    {
        if (!is_string($id) || preg_match(WireContext::UUID_V7, $id) !== 1) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }

        return $id;
    }

    public static function body(Request $request): string
    {
        $body = $request->getContent();
        if ($body === '') {
            return '{}';
        }
        if (strlen($body) > 32768) {
            throw OrganizationProblems::fromCode('payload_too_large', 413);
        }

        try {
            $json = (new JcsCanonicalizer())->canonicalize($body, zeroFloat: true);
        } catch (JsonException) {
            throw OrganizationProblems::fromCode('invalid_json', 400);
        }
        if (!str_starts_with($json, '{') || str_contains($json, '\\u0000')) {
            throw OrganizationProblems::fromCode('invalid_json', 400);
        }

        return $json;
    }

    public static function input(Request $request, array $rules): array
    {
        $input = json_decode(self::body($request), true, 512, JSON_THROW_ON_ERROR);
        $validator = Validator::make($input, $rules);
        $fields = array_filter(array_keys($rules), static fn (string $key): bool => !str_contains($key, '.'));
        if (array_diff(array_keys($input), $fields) !== [] || $validator->fails()) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }

        return $validator->validated();
    }

    public static function key(Request $request): string
    {
        $headers = $request->headers->all('Idempotency-Key');
        if (count($headers) !== 1 || preg_match('/\A[!-~]{1,96}\z/', $headers[0]) !== 1 || str_contains($headers[0], ',')) {
            throw OrganizationProblems::fromCode('invalid_idempotency_key', 400);
        }

        return $headers[0];
    }

    public static function limit(Request $request, int $default = 25, int $max = 100): int
    {
        $input = $request->query->all()['limit'] ?? (string) $default;
        if ((!is_string($input) && !is_int($input)) || preg_match('/\A[1-9][0-9]{0,2}\z/', (string) $input) !== 1 || (int) $input > $max) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }

        return (int) $input;
    }
}
