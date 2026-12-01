<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Presentation\Http\Resources;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class VerticalProblem
{
    public static function response(int $status, string $code): JsonResponse
    {
        return new JsonResponse([
            'type' => 'urn:flexcrm:error:'.$code,
            'title' => Response::$statusTexts[$status],
            'status' => $status,
            'error_code' => $code,
        ], $status, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store']);
    }
}
