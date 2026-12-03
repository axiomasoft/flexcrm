<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Presentation\Http\Controllers;

use FlexCrm\Modules\Calendar\Application\Services\BookResourceHandler;
use FlexCrm\Modules\Calendar\Application\Services\CalendarDirectoryService;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Presentation\Http\Requests\CalendarRequest as Input;
use FlexCrm\Modules\Calendar\Presentation\Http\Resources\CalendarResource as View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ResourceBookingController
{
    public function __construct(private BookResourceHandler $bookings, private CalendarDirectoryService $directory) {}

    public function index(): JsonResponse
    {
        return new JsonResponse(array_map(View::resource(...), $this->directory->resources()));
    }

    public function show(string $id): JsonResponse
    {
        return new JsonResponse(View::resource($this->directory->resources($id)));
    }

    public function save(Request $request, ?string $id = null): JsonResponse
    {
        return new JsonResponse(View::resource($this->directory->saveResource($id, Input::validated($request, Input::resource($id === null)))),
            $id === null ? 201 : 200);
    }

    public function delete(string $id): Response
    {
        $this->directory->saveResource($id, [], true);

        return new Response(status: 204);
    }

    public function book(Request $request): JsonResponse
    {
        $input = Input::validated($request, [
            'resource_id' => ['required', 'uuid'], 'event_id' => ['nullable', 'uuid'],
            'starts_at' => ['required', ...Input::INSTANT], 'ends_at' => ['required', ...Input::INSTANT],
            'recurring' => ['boolean'], 'rrule' => ['nullable', 'string', 'max:4096'], 'hold_seconds' => ['integer', 'between:120,1800'],
        ]);
        $key = $request->header('Idempotency-Key');
        if (!is_string($key) || !preg_match('/\A[!-~]{1,128}\z/', $key)) {
            throw CalendarProblems::invalid('A valid Idempotency-Key is required.');
        }

        return new JsonResponse($this->bookings->book($input, $key), 201);
    }

    public function release(string $id): Response
    {
        $this->bookings->release($id);

        return new Response(status: 204);
    }
}
