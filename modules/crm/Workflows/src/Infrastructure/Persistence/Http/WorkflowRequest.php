<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Persistence\Http;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Workflows\Domain\Approval\ApprovalSpec;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use JsonException;

final class WorkflowRequest
{
    public static function input(Request $request, array $rules): array
    {
        self::command($request);
        $raw = $request->getContent() ?: '{}';
        if (strlen($raw) > 262_144 || !str_starts_with(ltrim($raw), '{')) {
            throw WorkflowsProblems::fromCode('validation_failed');
        }
        try {
            $json = (new JcsCanonicalizer())->canonicalize($raw, true);
            $input = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException|JsonException|WireError) {
            throw WorkflowsProblems::fromCode('validation_failed');
        }
        $validator = Validator::make($input, $rules);
        if (array_diff_key($input, $rules) !== [] || $validator->fails()) {
            throw WorkflowsProblems::fromCode('validation_failed');
        }

        return $validator->validated();
    }

    public static function command(Request $request): string
    {
        $keys = $request->headers->all('Idempotency-Key');
        $key = $keys[0] ?? '';
        if (count($keys) !== 1 || preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $key) !== 1) {
            throw WorkflowsProblems::fromCode('idempotency_key_required', 400);
        }

        return $key;
    }

    public static function after(Request $request): ?string
    {
        $after = $request->query('after');
        if ($after !== null && !ApprovalSpec::uuid($after)) {
            throw WorkflowsProblems::fromCode('validation_failed');
        }

        return $after;
    }

    public static function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => $data], $status, ['Cache-Control' => 'no-store']);
    }
}
