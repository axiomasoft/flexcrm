<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http;

use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class MessengerProblemResponse
{
    public static function register(Handler $handler): void
    {
        $handler->renderable(self::render(...));
    }

    public static function render(MessengerProblem $problem): JsonResponse
    {
        return new JsonResponse([
            'type' => '/problems/'.$problem->problemCode,
            'title' => Response::$statusTexts[$problem->status],
            'status' => $problem->status,
            'code' => $problem->problemCode,
        ], $problem->status, ['Content-Type' => 'application/problem+json']);
    }
}
