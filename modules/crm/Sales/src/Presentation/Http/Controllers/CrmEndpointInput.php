<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Controllers;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Access\CrmJsonDecoder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class CrmEndpointInput
{
    public static function body(Request $request, array $rules): array
    {
        $raw = $request->getContent();

        return self::validate($raw === '' ? [] : CrmJsonDecoder::decode($raw), $rules);
    }

    public static function validate(array $data, array $rules): array
    {
        $validator = Validator::make($data, $rules);
        if ($validator->fails() || array_diff_key($data, $rules) !== []) {
            throw SalesProblems::invalidInput();
        }

        return $validator->validated();
    }

    /** @return array{key: string, hash: string} */
    public static function command(Request $request, array $context): array
    {
        $key = $request->headers->all('Idempotency-Key');
        if (count($key) !== 1 || !preg_match('/\A[!-~]{1,128}\z/', $key[0])) {
            throw SalesProblems::invalidInput();
        }

        return ['key' => $key[0], 'hash' => CrmJsonDecoder::digest(['method' => $request->method(), 'input' => $context])];
    }

    public static function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => $data], $status, ['Cache-Control' => 'no-store']);
    }
}
