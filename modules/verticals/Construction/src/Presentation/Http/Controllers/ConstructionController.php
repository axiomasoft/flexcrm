<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Presentation\Http\Controllers;

use FlexCrm\Verticals\Construction\Application\AssembleAndSignKsActHandler;
use FlexCrm\Verticals\Construction\Application\LogDailyWorkHandler;
use FlexCrm\Verticals\Construction\Application\ManageObjectHandler;
use FlexCrm\Verticals\Construction\Application\ManageRequestAndWorkOrderHandler;
use FlexCrm\Verticals\Construction\Application\ValidateEstimate421PrHandler;
use FlexCrm\Verticals\Construction\Contracts\ConstructionQueryPort;
use FlexCrm\Verticals\Construction\Presentation\Http\Requests\ConstructionRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ConstructionController
{
    public function __construct(private ConstructionQueryPort $query) {}

    public function objects(): JsonResponse
    {
        return response()->json(['data' => $this->query->objects()]);
    }

    public function orders(): JsonResponse
    {
        return response()->json(['data' => $this->query->workOrders()]);
    }

    public function acts(): JsonResponse
    {
        return response()->json(['data' => $this->query->acts()]);
    }

    public function createObject(Request $request, ManageObjectHandler $handler): JsonResponse
    {
        return response()->json(['id' => $handler->create(ConstructionRequest::data($request, 'object'))], 201);
    }

    public function updateObject(Request $request, ManageObjectHandler $handler, string $id): Response
    {
        $input = ConstructionRequest::data($request, 'object_update');
        abort_if($input === [], 422);
        abort_unless($handler->update($id, $input), 404);
        return response()->noContent();
    }

    public function createRequest(Request $request, ManageRequestAndWorkOrderHandler $handler): JsonResponse
    {
        return response()->json(['id' => $handler->request(ConstructionRequest::data($request, 'request'))], 201);
    }

    public function createOrder(Request $request, ManageRequestAndWorkOrderHandler $handler): JsonResponse
    {
        return response()->json(['id' => $handler->workOrder(ConstructionRequest::data($request, 'order'))], 201);
    }

    public function recordWork(Request $request, LogDailyWorkHandler $handler): JsonResponse
    {
        return response()->json(['id' => $handler->record(ConstructionRequest::data($request, 'work'))], 201);
    }

    public function createAct(Request $request, AssembleAndSignKsActHandler $handler): JsonResponse
    {
        $input = ConstructionRequest::data($request, 'act');
        abort_if(($input['act_kind'] === 'ks3') !== ($input['lines'] === []), 422);
        return response()->json(['id' => $handler->assemble($input)], 201);
    }

    public function reviewAct(AssembleAndSignKsActHandler $handler, string $id): Response
    {
        $handler->submitForReview($id);
        return response()->noContent();
    }

    public function validateEstimate(Request $request, ValidateEstimate421PrHandler $handler, string $id): JsonResponse
    {
        $input = $request->validate([
            'source_ref' => ['required', 'string', 'max:512', 'regex:/\Avaulter:[a-zA-Z0-9_:.\/-]+\z/'],
            'source_sha256' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
        ]);
        $operationId = $handler->enqueue($id, $input['source_ref'], $input['source_sha256']);
        return response()->json(['operation_id' => $operationId, 'status' => 'validating'], 202);
    }

    public function reserveAct(AssembleAndSignKsActHandler $handler, string $id): JsonResponse
    {
        return response()->json(['operation_id' => $handler->reserve($id), 'status' => 'pending_sign'], 202);
    }
}
