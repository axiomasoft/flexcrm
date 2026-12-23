<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeMergeAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OfficeMergeController
{
    public function __construct(
        private readonly OfficeMergeAdapter $adapter,
    ) {}

    public function preview(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->all();

        return new JsonResponse($this->adapter->preview($payload), 201, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function commit(Request $request, string $planId): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->all();
        $result = $this->adapter->commit($planId, $payload);

        return new JsonResponse($result, (int) ($result['http_status'] ?? 200), [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function status(string $planId): JsonResponse
    {
        $status = $this->adapter->status($planId);
        if ($status === null) {
            return new JsonResponse(['error_code' => 'plan_not_found', 'plan_id' => $planId], 404, [
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return new JsonResponse($status, 200, [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
