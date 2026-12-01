<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Presentation\Http\Controllers;

use FlexCrm\Modules\Calendar\Application\Services\ManageEventHandler;
use FlexCrm\Modules\Calendar\Presentation\Http\Requests\CalendarRequest as Input;
use FlexCrm\Modules\Calendar\Presentation\Http\Resources\CalendarResource as View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class CalendarEventController
{
    public function __construct(private ManageEventHandler $events) {}

    public function index(Request $request): JsonResponse
    {
        $input = Input::validated($request, Input::window() + ['calendar_id' => ['required', 'uuid']], true);

        return new JsonResponse($this->events->list($input['calendar_id'], ...Input::dates($input)));
    }

    public function show(string $id): JsonResponse
    {
        return new JsonResponse(View::event($this->events->read($id)));
    }

    public function save(Request $request, ?string $id = null): JsonResponse
    {
        return new JsonResponse(View::event($this->events->save($id, Input::validated($request, Input::event($id === null)))),
            $id === null ? 201 : 200);
    }

    public function delete(Request $request, string $id): Response
    {
        $options = Input::validated($request, ['scope' => ['in:this_only,this_and_following,all'],
            'recurrence_id' => Input::INSTANT], true);
        $this->events->save($id, ['status' => 'cancelled'] + $options);

        return new Response(status: 204);
    }

    public function respond(Request $request, string $id): Response
    {
        $input = Input::validated($request, ['partstat' => ['required', 'in:accepted,declined,tentative']]);
        $this->events->respond($id, $input['partstat']);

        return new Response(status: 204);
    }
}
