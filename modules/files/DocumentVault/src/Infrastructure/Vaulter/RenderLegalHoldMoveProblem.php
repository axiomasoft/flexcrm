<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\JsonResponse;

final class RenderLegalHoldMoveProblem
{
    public static function register(ExceptionHandler $handler): void
    {
        if ($handler instanceof Handler) {
            $handler->renderable(static function (QueryException $error): ?JsonResponse {
                if (($error->errorInfo[0] ?? null) !== 'P0423') {
                    return null;
                }

                return new JsonResponse([
                    'type' => 'urn:flexcrm:error:legal_hold_active',
                    'title' => 'Locked',
                    'status' => 423,
                    'error_code' => 'legal_hold_active',
                    'retryable' => false,
                ], 423, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'private, no-store']);
            });
        }
    }
}
