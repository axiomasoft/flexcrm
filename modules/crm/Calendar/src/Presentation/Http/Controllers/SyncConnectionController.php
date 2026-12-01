<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Presentation\Http\Controllers;

use FlexCrm\Modules\Calendar\Application\Services\ManageSyncConnectionsService;
use FlexCrm\Modules\Calendar\Presentation\Http\Requests\CalendarRequest as Input;
use FlexCrm\Modules\Calendar\Presentation\Http\Resources\CalendarResource as View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class SyncConnectionController
{
    public function __construct(private ManageSyncConnectionsService $sync) {}

    public function index(): JsonResponse
    {
        return new JsonResponse(array_map(View::sync(...), $this->sync->read(null)));
    }

    public function show(string $id): JsonResponse
    {
        return new JsonResponse(View::sync($this->sync->read($id)));
    }

    public function save(Request $request, ?string $id = null): JsonResponse
    {
        $fields = Input::validated($request, Input::syncConnection($id === null));

        return new JsonResponse(View::sync($this->sync->save($id, $fields)), $id === null ? 201 : 200);
    }

    public function delete(string $id): Response
    {
        $this->sync->delete($id);

        return new Response(status: 204);
    }

    public function sync(string $id): JsonResponse
    {
        return new JsonResponse($this->sync->synchronize($id));
    }
}
