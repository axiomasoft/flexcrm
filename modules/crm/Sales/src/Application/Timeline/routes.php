<?php

declare(strict_types=1);

use FlexCrm\Modules\Sales\Application\Actions\ReadDealActivityAction;
use FlexCrm\Modules\Sales\Application\Activity\Services\CreateActivityService;
use FlexCrm\Modules\Sales\Application\Analytics\Actions\ReadCrmAnalyticsAction;
use FlexCrm\Modules\Sales\Application\Conversation\Actions\ClaimConversationAction;
use FlexCrm\Modules\Sales\Application\Conversation\Actions\ListConversationsAction;
use FlexCrm\Modules\Sales\Application\Dtos\ReadDealActivityInput;
use FlexCrm\Modules\Sales\Application\Health\Actions\CreateHealthOverrideAction;
use FlexCrm\Modules\Sales\Application\Health\Actions\ReadAccountHealthAction;
use FlexCrm\Modules\Sales\Application\Timeline\Actions\AddTimelineNoteAction;
use FlexCrm\Modules\Sales\Application\Timeline\Actions\ChangeTimelineEntryAction;
use FlexCrm\Modules\Sales\Application\Timeline\Actions\ReadTimelineAction;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Activity\ActivityInput;
use FlexCrm\Modules\Sales\Domain\Analytics\AnalyticsReport;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineCursor;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;
use FlexCrm\Modules\Sales\Infrastructure\Access\CrmHttpBoundary;
use FlexCrm\Modules\Sales\Infrastructure\Access\CrmJsonDecoder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

$validate = static function (array $input, array $rules): array {
    $validator = Validator::make($input, $rules);
    if ($validator->fails() || array_diff_key($input, $rules) !== []) {
        throw SalesProblems::invalidInput();
    }

    return $validator->validated();
};
$body = static fn (Request $request): array => CrmJsonDecoder::decode($request->getContent() === '' ? '{}' : $request->getContent());
$command = static function (Request $request, array $data): array {
    $key = $request->header('Idempotency-Key');
    if (!is_string($key) || preg_match('/\A[!-~]{1,128}\z/', $key) !== 1) {
        throw SalesProblems::invalidInput();
    }

    return ['key' => $key, 'hash' => CrmJsonDecoder::digest(['path' => $request->getPathInfo(), 'input' => $data])];
};
$targetRules = ['entity_type' => ['required', 'in:company,contact,request,lead,deal'], 'entity_id' => ['required', 'uuid']];
$target = static fn (array $row): TimelineTarget => new TimelineTarget($row['entity_type'], strtolower($row['entity_id']), (bool) ($row['is_primary'] ?? false));
$datetime = 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s\Z,Y-m-d\TH:i:s.u\Z';
$json = static fn (array $data, int $status = 200): JsonResponse => new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);

Route::prefix('api/v1/crm')->middleware(['api', CrmHttpBoundary::class])->group(static function () use (
    $validate, $body, $command, $targetRules, $target, $datetime, $json,
): void {
    Route::get('timeline', static function (Request $request, ReadDealActivityAction $read) use ($validate, $targetRules, $datetime, $json): JsonResponse {
        $input = $validate($request->query(), $targetRules + [
            'after_id' => ['required_with:after_at', 'uuid'],
            'after_at' => ['required_with:after_id', $datetime],
            'include_related' => ['sometimes', 'string', 'regex:/\A(?:contacts|company)(?:,(?:contacts|company))?\z/'],
            'actionable' => ['sometimes', 'in:true,false,1,0'],
            'source' => ['sometimes', 'string', 'in:crm,calendar,tasks,commerce,messenger,files,system'],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        return $json($read->execute(ReadDealActivityInput::fromQuery($input)));
    })->middleware('throttle:api-read');

    Route::post('timeline', static function (Request $request, AddTimelineNoteAction $add) use ($validate, $body, $command, $targetRules, $target, $json): JsonResponse {
        $input = $validate($body($request), $targetRules + [
            'body' => ['required', 'string', 'max:12000'], 'visibility_scope' => ['sometimes', 'in:public_to_record,internal_team,finance_restricted,private_author'],
        ]);
        $visibility = TimelineVisibility::from($input['visibility_scope'] ?? 'public_to_record');

        return $json(['data' => $add->execute($target($input), $visibility, $input['body'], $command($request, $input))], 201);
    })->middleware('throttle:api-write');

    foreach ([false, true] as $hide) {
        Route::match([$hide ? 'POST' : 'PATCH'], $hide ? 'timeline/{id}/hide' : 'timeline/{id}',
            static function (Request $request, string $id, ChangeTimelineEntryAction $change) use ($hide, $validate, $body, $command, $targetRules, $target): Response {
                $field = $hide ? 'hide_reason' : 'body';
                $input = $validate($body($request), $targetRules + [$field => ['required', 'string', 'max:12000']]);
                $change->execute($target($input), strtolower($id), $input[$field], $hide, $command($request, $input));

                return new Response(status: 204);
            })->whereUuid('id')->middleware('throttle:api-write');
    }

    Route::get('conversations', static function (Request $request, ListConversationsAction $list) use ($validate, $json): JsonResponse {
        $input = $validate($request->query(), ['queue_department_id' => ['sometimes', 'uuid'], 'after' => ['sometimes', 'uuid']]);

        return $json(['data' => $list->execute($input['queue_department_id'] ?? null, $input['after'] ?? null)]);
    })->middleware('throttle:api-read');

    foreach ([false, true] as $direct) {
        Route::post($direct ? 'conversations/{id}/claim' : 'conversations/claim-next',
            static function (Request $request, ClaimConversationAction $claim) use ($direct, $validate, $body, $command, $json): Response {
                $rules = ['queue_department_id' => ['sometimes', 'nullable', 'uuid']];
                if ($direct) {
                    $rules['version'] = ['required', 'integer', 'between:1,2147483647'];
                }
                $input = $validate($body($request), $rules);
                $id = $direct ? strtolower((string) $request->route('id')) : null;
                $result = $claim->execute($input['queue_department_id'] ?? null, $id, isset($input['version']) ? (int) $input['version'] : null, $command($request, $input));

                return $result === null ? new Response(status: 204) : $json(['data' => $result]);
            })->whereUuid('id')->middleware('throttle:api-write');
    }

    Route::post('activities', static function (Request $request, CreateActivityService $create) use ($validate, $body, $target, $command, $datetime, $json): JsonResponse {
        $input = $validate($body($request), [
            'activity_type' => ['required', 'in:email,call,meeting'], 'status' => ['required', 'in:planned,done,canceled,missed'],
            'direction' => ['required', 'in:in,out'], 'subject' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:12000'],
            'scheduled_at' => ['sometimes', 'nullable', $datetime], 'due_at' => ['sometimes', 'nullable', $datetime],
            'completed_at' => ['sometimes', 'nullable', $datetime], 'duration_sec' => ['sometimes', 'nullable', 'integer', 'between:0,2147483647'],
            'is_private' => ['sometimes', 'boolean'], 'calendar_event_id' => ['sometimes', 'nullable', 'uuid'],
            'email_meta' => ['sometimes', 'array:message_id'], 'email_meta.message_id' => ['required_with:email_meta', 'string', 'max:998'],
            'targets' => ['required', 'array', 'list', 'min:1', 'max:50'], 'targets.*' => ['required', 'array:entity_type,entity_id,is_primary'],
            'targets.*.entity_type' => ['required', 'in:company,contact,request,lead,deal'], 'targets.*.entity_id' => ['required', 'uuid'],
            'targets.*.is_primary' => ['sometimes', 'boolean'],
        ]);
        $instant = static fn (string $key): ?DateTimeImmutable => isset($input[$key]) ? new DateTimeImmutable($input[$key]) : null;
        $activity = new ActivityInput(
            $input['activity_type'], $input['status'], $input['direction'], $input['subject'], array_map($target, $input['targets']),
            $input['description'] ?? null, $instant('scheduled_at'), $instant('due_at'), $instant('completed_at'),
            isset($input['duration_sec']) ? (int) $input['duration_sec'] : null, (bool) ($input['is_private'] ?? false),
            $input['calendar_event_id'] ?? null, $input['email_meta'] ?? null,
        );
        $receipt = $create->execute($activity, $command($request, $input));

        return $json(['data' => $receipt], $receipt['created'] ? 201 : 200);
    })->middleware('throttle:api-write');

    foreach (AnalyticsReport::cases() as $report) {
        Route::get('analytics/'.$report->value, static function (Request $request, ReadCrmAnalyticsAction $read) use ($report, $validate, $json): JsonResponse {
            $rules = $report === AnalyticsReport::Rotten ? [] : ['date' => ['sometimes', 'date_format:Y-m-d']];
            $input = $validate($request->query(), $rules);

            return $json(['data' => $read->execute($report, $input['date'] ?? null)]);
        })->middleware('throttle:api-read');
    }

    Route::get('analytics/health', static function (Request $request, ReadAccountHealthAction $read) use ($validate, $json): JsonResponse {
        $input = $validate($request->query(), ['crm_company_id' => ['required', 'uuid']]);

        return $json(['data' => $read->execute(strtolower($input['crm_company_id']))]);
    })->middleware('throttle:api-read');

    Route::post('companies/{id}/health-override', static function (Request $request, string $id, CreateHealthOverrideAction $create) use ($validate, $body, $datetime, $command, $json): JsonResponse {
        $input = $validate($body($request), [
            'override_score' => ['required_without:override_band', 'nullable', 'integer', 'between:0,100'],
            'override_band' => ['required_without:override_score', 'nullable', 'in:healthy,watch,at_risk'],
            'reason' => ['required', 'string', 'max:2000'],
            'expires_at' => ['required', $datetime],
        ]);
        $receipt = $create->execute(strtolower($id), isset($input['override_score']) ? (int) $input['override_score'] : null,
            $input['override_band'] ?? null, $input['reason'], new DateTimeImmutable($input['expires_at']), $command($request, $input));

        return $json(['data' => $receipt], 201);
    })->whereUuid('id')->middleware('throttle:api-write');
});
