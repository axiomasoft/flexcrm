<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Presentation\Http\Controllers;

use FlexCrm\Modules\Calendar\Application\Services\ManageEventHandler;
use FlexCrm\Modules\Calendar\Presentation\Http\Requests\CalendarRequest as Input;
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
        return new JsonResponse($this->events->read($id));
    }

    public function save(Request $request, ?string $id = null): JsonResponse
    {
        $key = Input::optionalIdempotencyKey($request);
        $payload = Input::validated($request, Input::event($id === null));

        return new JsonResponse($this->events->save($id, $payload, $key), $id === null ? 201 : 200);
    }

    public function delete(Request $request, string $id): Response
    {
        $key = Input::optionalIdempotencyKey($request);
        $options = Input::validated($request, [
            'scope' => ['in:this_only,this_and_following,all'],
            'recurrence_id' => ['nullable', ...Input::INSTANT],
            'version' => ['integer', 'min:1'],
        ], true);
        $this->events->delete($id, $options, $key);

        return new Response(status: 204);
    }

    public function respond(Request $request, string $id): Response
    {
        $key = Input::optionalIdempotencyKey($request);
        $input = Input::validated($request, [
            'partstat' => ['required', 'in:accepted,declined,tentative'],
            'version' => ['integer', 'min:1'],
        ]);
        $this->events->respond(
            $id,
            $input['partstat'],
            isset($input['version']) ? (int) $input['version'] : null,
            $key,
        );

        return new Response(status: 204);
    }
}
