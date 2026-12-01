<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Http;

use FlexCrm\Modules\Feed\Contracts\FeedProblem;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class FeedProblemResponse
{
    public static function register(Handler $handler): void
    {
        $handler->renderable(static function (FeedProblem $error, Request $request): JsonResponse {
            return new JsonResponse([
                'type' => 'urn:flexcrm:problem:social:'.$error->problem,
                'status' => $error->status,
            ], $error->status, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store']);
        });
    }
}
