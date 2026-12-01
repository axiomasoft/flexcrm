<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Presentation\Http\Controllers;

use FlexCrm\Modules\Calendar\Application\Actions\IssueCaldavPasswordAction;
use FlexCrm\Modules\Calendar\Application\Services\CalendarDirectoryService;
use FlexCrm\Modules\Calendar\Presentation\Http\Requests\CalendarRequest as Input;
use FlexCrm\Modules\Calendar\Presentation\Http\Resources\CalendarResource as View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class CalendarDirectoryController
{
    public function __construct(private CalendarDirectoryService $service, private IssueCaldavPasswordAction $passwords) {}

    public function index(): JsonResponse
    {
        return new JsonResponse(array_map(View::calendar(...), $this->service->calendars()));
    }

    public function show(string $id): JsonResponse
    {
        return new JsonResponse(View::calendar($this->service->calendars($id)));
    }

    public function save(Request $request, ?string $id = null): JsonResponse
    {
        $input = Input::validated($request, [
            'name' => [$id === null ? 'required' : 'sometimes', 'string', 'max:255'],
            'kind' => [$id === null ? 'sometimes' : 'prohibited', 'in:personal,group,company,resource'],
            'group_id' => [$id === null ? 'sometimes' : 'prohibited', 'uuid', 'required_if:kind,group'],
            'is_default' => ['boolean'], 'company_default_acl' => ['in:none,view_busy,view,edit'],
        ]);

        return new JsonResponse(View::calendar($this->service->save($id, $input)), $id === null ? 201 : 200);
    }

    public function delete(string $id): Response
    {
        $this->service->delete($id);

        return new Response(status: 204);
    }

    public function share(Request $request, string $id): Response
    {
        $this->service->share($id, Input::validated($request, [
            'grantee_type' => ['required', 'in:user,department,group'], 'grantee_id' => ['required', 'uuid'],
            'access_level' => ['required', 'in:view_busy,view,edit'],
        ]));

        return new Response(status: 204);
    }

    public function freeBusy(Request $request): JsonResponse
    {
        $input = Input::validated($request, Input::window() + [
            'calendar_ids' => ['required', 'array', 'list', 'max:20'], 'calendar_ids.*' => ['uuid', 'distinct'],
        ], true);

        return new JsonResponse($this->service->freeBusy($input['calendar_ids'], ...Input::dates($input)));
    }

    public function bookingType(Request $request): JsonResponse
    {
        $input = Input::validated($request, [
            'slug' => ['required', 'alpha_dash:ascii', 'max:100'], 'assignment_mode' => ['required', 'in:single,collective,round_robin'],
            'fixed_hosts' => ['present', 'array', 'list', 'max:20'], 'fixed_hosts.*' => ['uuid', 'distinct'],
            'round_robin' => ['array', 'max:20'], 'round_robin.*' => ['integer:strict', 'between:1,10000'],
            'hold_ttl_seconds' => ['integer', 'between:120,1800'], 'duration_minutes' => ['integer', 'between:5,480'],
            'pdn_consent_version' => ['required', 'string', 'max:100'], 'pdn_consent_text_sha256' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
        ]);

        return new JsonResponse(['public_token' => $this->service->publishBookingType($input)], 201);
    }

    public function password(): JsonResponse
    {
        return new JsonResponse(['app_password' => $this->passwords->execute()], 201);
    }
}
