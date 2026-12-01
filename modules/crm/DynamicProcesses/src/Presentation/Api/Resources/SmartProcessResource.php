<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Presentation\Api\Resources;

use Illuminate\Http\JsonResponse;

final class SmartProcessResource
{
    public static function respond(array $data, int $status = 200, array $meta = []): JsonResponse
    {
        return new JsonResponse(['data' => $data] + $meta, $status, ['Cache-Control' => 'no-store']);
    }
}
