<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Http;

use Closure;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Vaulter\Exceptions\Contracts\ProblemException;

final class RenderVaultProblem
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            return $next($request);
        } catch (UploadRefusal $failure) {
            return self::problem($failure->problem, $failure->status, $failure->retryable || $failure->status === 503);
        } catch (Throwable $failure) {
            if (!$failure instanceof ProblemException) {
                throw $failure;
            }

            return self::problem($failure->problemCode(), $failure->httpStatus(), false);
        }
    }

    private static function problem(string $code, int $status, bool $retryable): JsonResponse
    {
        return new JsonResponse(
            ['type' => 'about:blank', 'status' => $status, 'code' => $code, 'retryable' => $retryable],
            $status,
            ['Cache-Control' => 'private, no-store', 'Content-Type' => 'application/problem+json'],
        );
    }
}
