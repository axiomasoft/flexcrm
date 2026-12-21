<?php

declare(strict_types=1);

use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Sales\Application\Actions\ReadPipelineViewAction;
use FlexCrm\Modules\Sales\Application\Actions\ReadQualificationAction;
use FlexCrm\Modules\Sales\Application\Deal\Actions\ReplaceDealItemsAction;
use FlexCrm\Modules\Sales\Application\Dtos\ReadPipelineViewInput;
use FlexCrm\Modules\Sales\Application\Dtos\ReadQualificationInput;
use FlexCrm\Modules\Sales\Application\Lead\Actions\ConvertLeadAction;
use FlexCrm\Modules\Sales\Application\Lead\Actions\SetLeadModeAction;
use FlexCrm\Modules\Sales\Application\Relation\Actions\CreateRelationAction;
use FlexCrm\Modules\Sales\Application\Request\Services\ConvertRequestService;
use FlexCrm\Modules\Sales\Application\Stage\Actions\ChangeSalesRecordAction;
use FlexCrm\Modules\Sales\Application\Stage\Actions\CreateSalesRecordAction;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesRecordFields;
use FlexCrm\Modules\Sales\Application\Stage\Actions\ReadSalesRecordAction;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\StageTransitionGuard;
use FlexCrm\Modules\Sales\Domain\Relation\RelationEndpoint;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Sales\Infrastructure\Access\CrmHttpBoundary;
use FlexCrm\Modules\Sales\Infrastructure\Access\CrmJsonDecoder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

$validate = static function (Request $request, array $rules): array {
    $input = CrmJsonDecoder::decode($request->getContent());
    $topLevelRules = array_filter($rules, static fn (string $k): bool => !str_contains($k, '.'), ARRAY_FILTER_USE_KEY);
    $validator = Validator::make($input, $rules);
    if ($validator->fails() || array_diff_key($input, $topLevelRules) !== []) {
        throw SalesProblems::invalidInput();
    }

    return $validator->validated();
};
$exactAmounts = static function (array $input): array {
    foreach (['estimated_amount_minor', 'amount_minor'] as $amount) {
        if (isset($input[$amount])) {
            try {
                $input[$amount] = ZeroFloatAssertion::parseMinorUnitsInt($input[$amount]);
            } catch (InvalidArgumentException) {
                throw SalesProblems::invalidInput();
            }
        }
    }

    return $input;
};
$key = static function (Request $request): string {
    $key = $request->header('Idempotency-Key');
    if (!is_string($key) || preg_match('/\A[!-~]{1,128}\z/', $key) !== 1) {
        throw SalesProblems::invalidInput();
    }

    return $key;
};
$hash = static fn (Request $request): string => 'jcs-sha256-v1:'.hash('sha256',
    (new JcsCanonicalizer())->canonicalize($request->getContent(), zeroFloat: true));
$command = static fn (Request $request): array => [
    'key' => $key($request), 'hash' => CrmJsonDecoder::digest(['id' => strtolower((string) $request->route('id')), 'input_hash' => $hash($request)]),
];
$json = static fn (array $data, int $status = 200): JsonResponse => new JsonResponse(
    ['data' => $data], $status, ['Cache-Control' => 'no-store'],
);

Route::prefix('api/v1/crm')->middleware(['api', CrmHttpBoundary::class])->group(static function () use ($validate, $key, $hash, $json, $command, $exactAmounts): void {
    foreach (SalesEntity::cases() as $entity) {
        $path = $entity->value.'s';
        Route::post($path, static function (Request $request, CreateSalesRecordAction $create) use ($entity, $validate, $key, $hash, $json, $exactAmounts): JsonResponse {
            $rules = ['pipeline_id' => ['sometimes', 'uuid'], 'currency' => ['sometimes', 'regex:/\A[A-Z]{3}\z/']];
            $rules += match ($entity) {
                SalesEntity::Request => [
                    'subject' => ['required', 'string', 'max:255'], 'intake_channel' => ['required', 'string', 'max:32'],
                    'description' => ['sometimes', 'nullable', 'string', 'max:12000'],
                    'external_ref' => ['sometimes', 'nullable', 'string', 'max:255'],
                    'requester_name' => ['sometimes', 'nullable', 'string', 'max:380'],
                    'requester_company_name' => ['sometimes', 'nullable', 'string', 'max:255'],
                    'estimated_amount_minor' => ['sometimes', 'regex:/\A[0-9]+\z/'],
                    'sourceRef' => ['sometimes', 'nullable', 'array:type,id'],
                    'sourceRef.type' => ['required_with:sourceRef', 'in:conversation'],
                    'sourceRef.id' => ['required_with:sourceRef', 'uuid'],
                    'campaignProof' => ['sometimes', 'nullable', 'string', 'max:2048'],
                ],
                SalesEntity::Lead => ['title' => ['required', 'string', 'max:255'], 'estimated_amount_minor' => ['sometimes', 'regex:/\A[0-9]+\z/']],
                SalesEntity::Deal => ['title' => ['required', 'string', 'max:255'], 'amount_minor' => ['sometimes', 'regex:/\A[0-9]+\z/']],
            };
            $input = $exactAmounts($validate($request, $rules));

            return $json($create->execute($entity, $input, $key($request), $hash($request)), 201);
        })->middleware('throttle:api-write');
        if ($entity === SalesEntity::Request) {
            Route::get($path, static function (Request $request, ReadQualificationAction $read): JsonResponse {
                return new JsonResponse(
                    $read->execute(ReadQualificationInput::fromQuery($request->query())),
                    200,
                    ['Cache-Control' => 'no-store'],
                );
            })->middleware('throttle:api-read');
        } elseif ($entity === SalesEntity::Deal) {
            Route::get($path, static function (Request $request, ReadPipelineViewAction $read): JsonResponse {
                return new JsonResponse(
                    $read->execute(ReadPipelineViewInput::fromQuery($request->query())),
                    200,
                    ['Cache-Control' => 'no-store'],
                );
            })->middleware('throttle:api-read');
        } else {
            Route::get($path, static function (Request $request, ReadSalesRecordAction $read) use ($entity, $json): JsonResponse {
                $after = $request->query('after');
                if ($after !== null && (!is_string($after) || !Illuminate\Support\Str::isUuid($after))) {
                    throw SalesProblems::invalidInput();
                }

                return $json($read->page($entity, $after));
            })->middleware('throttle:api-read');
        }
        Route::get($path.'/{id}', static fn (string $id, ReadSalesRecordAction $read): JsonResponse =>
            $json($read->execute($entity, $id)))->whereUuid('id')->middleware('throttle:api-read');
        Route::patch($path.'/{id}', static function (Request $request, string $id, ChangeSalesRecordAction $change) use ($entity, $validate, $command, $json, $exactAmounts): JsonResponse {
            $rules = array_intersect_key([
                'subject' => ['sometimes', 'required', 'string', 'max:255'],
                'title' => ['sometimes', 'required', 'string', 'max:255'],
                'description' => ['sometimes', 'nullable', 'string', 'max:12000'],
                'requester_name' => ['sometimes', 'nullable', 'string', 'max:380'],
                'requester_company_name' => ['sometimes', 'nullable', 'string', 'max:255'],
                'estimated_amount_minor' => ['sometimes', 'regex:/\A[0-9]+\z/'],
                'amount_minor' => ['sometimes', 'regex:/\A[0-9]+\z/'],
                'win_probability' => ['sometimes', 'integer', 'between:0,100'],
                'forecast_category' => ['sometimes', 'in:pipeline,best_case,commit,omitted'],
            ], array_flip(SalesRecordFields::editable($entity)));
            $input = $exactAmounts($validate($request, $rules + ['version' => ['required', 'integer', 'min:1']]));
            $version = (int) $input['version'];
            unset($input['version']);

            return $json($change->execute($entity, strtolower($id), $version, $input, $command($request)));
        })->whereUuid('id')->middleware('throttle:api-write');
        Route::delete($path.'/{id}', static function (Request $request, string $id, ChangeSalesRecordAction $change) use ($entity, $validate, $command): Response {
            $input = $validate($request, ['version' => ['required', 'integer', 'min:1']]);
            $change->execute($entity, strtolower($id), (int) $input['version'], [], $command($request), archive: true);

            return new Response(status: 204);
        })->whereUuid('id')->middleware('throttle:api-write');
        Route::post($path.'/{id}/stage', static function (Request $request, string $id, StageTransitionGuard $move) use ($entity, $validate, $json, $command): JsonResponse {
            $input = $validate($request, [
                'stage_id' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:1'],
                'status' => ['sometimes', 'string', 'max:16'], 'reopen_reason' => ['sometimes', 'string', 'max:2000'],
                'lost_reason_id' => ['sometimes', 'uuid'], 'reason_id' => ['sometimes', 'uuid'],
            ]);
            return $json($move->move($entity, strtolower($id), strtolower($input['stage_id']), (int) $input['version'], $input['status'] ?? null,
                $input['reopen_reason'] ?? null, isset($input['lost_reason_id']) ? strtolower($input['lost_reason_id'])
                    : (isset($input['reason_id']) ? strtolower($input['reason_id']) : null), $command($request)));
        })->whereUuid('id')->middleware('throttle:api-write');
    }

    Route::post('requests/{id}/convert', static fn (Request $request, string $id, ConvertRequestService $convert): JsonResponse =>
        $json($convert->convert($id, $key($request), $request->getContent())))->whereUuid('id')->middleware('throttle:api-write');
    Route::post('leads/{id}/convert', static fn (Request $request, string $id, ConvertLeadAction $convert): JsonResponse =>
        $json($convert->execute($id, $key($request), $request->getContent())))->whereUuid('id')->middleware('throttle:api-write');
    Route::put('settings/lead-mode', static function (Request $request, SetLeadModeAction $mode) use ($validate, $command, $json): JsonResponse {
        $input = $validate($request, ['mode' => ['required', 'string']]);
        return $json($mode->execute($input['mode'], $command($request)));
    })->middleware('throttle:api-write');
    Route::put('deals/{id}/items', static function (Request $request, string $id, ReplaceDealItemsAction $items) use ($validate, $command, $json): JsonResponse {
        $input = $validate($request, [
            'version' => ['required', 'integer', 'min:1'], 'items' => ['present', 'array', 'list', 'max:500'],
            'doc_discount_type' => ['sometimes', 'in:none,percent,fixed'],
            'doc_discount_bps' => ['sometimes', 'integer', 'between:0,10000'],
            'doc_discount_minor' => ['sometimes', 'regex:/\A[0-9]+\z/'],
        ]);
        try {
            $fixed = ZeroFloatAssertion::parseMinorUnitsInt($input['doc_discount_minor'] ?? 0);
        } catch (InvalidArgumentException) {
            throw SalesProblems::invalidInput();
        }
        if (array_filter($input['items'], static fn (mixed $line): bool => !is_array($line)) !== []) {
            throw SalesProblems::invalidInput();
        }
        return $json($items->execute(strtolower($id), (int) $input['version'], $input['items'], $input['doc_discount_type'] ?? 'none',
            (int) ($input['doc_discount_bps'] ?? 0), $fixed, $command($request)));
    })->whereUuid('id')->middleware('throttle:api-write');
    Route::post('relations', static function (Request $request, CreateRelationAction $relations) use ($validate, $key, $hash, $json): JsonResponse {
        $input = $validate($request, [
            'relation_type' => ['required', 'string', 'max:64'],
            'source_type' => ['required', 'string', 'max:32'], 'source_id' => ['required', 'uuid'],
            'target_type' => ['required', 'string', 'max:32'], 'target_id' => ['required', 'uuid'],
            'metadata' => ['sometimes', 'array'],
        ]);
        $id = $relations->execute($input['relation_type'],
            new RelationEndpoint($input['source_type'], strtolower($input['source_id'])),
            new RelationEndpoint($input['target_type'], strtolower($input['target_id'])), $input['metadata'] ?? [],
            $key($request), $hash($request));

        return $json(['id' => $id], 201);
    })->middleware('throttle:api-write');
});
