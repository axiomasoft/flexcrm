<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Controllers;

use FlexCrm\Modules\Sales\Application\Deal\Services\DealQuoteLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class DealQuoteController
{
    public function __construct(private DealQuoteLinks $links) {}

    public function read(Request $request, string $parent, ?string $id = null): JsonResponse
    {
        $query = CrmEndpointInput::validate($request->query(), ['after' => ['sometimes', 'uuid']]);

        return CrmEndpointInput::json($this->links->read(strtolower($parent), $id === null ? null : strtolower($id), $query['after'] ?? null));
    }

    public function write(Request $request, string $parent, ?string $id = null): Response
    {
        $delete = $request->isMethod('DELETE');
        $input = CrmEndpointInput::body($request, $delete ? [] : ['quote_id' => ['required', 'uuid']]);
        $result = $this->links->write(strtolower($parent), $id === null ? null : strtolower($id),
            $delete ? null : strtolower($input['quote_id']), CrmEndpointInput::command($request, [$parent, $id, $input]));

        return $delete ? new Response(status: 204) : CrmEndpointInput::json($result, $id === null ? 201 : 200);
    }
}
