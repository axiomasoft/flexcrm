<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Presentation\Http;

use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityAuthBindings;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PDOException;
use Throwable;

final class IdentityHttpErrors
{
    public static function register(ExceptionHandler $handler): void
    {
        if ($handler instanceof Handler || method_exists($handler, 'dontReport')) {
            $handler->dontReport([IdentityProblem::class]);
        }
        if (!($handler instanceof Handler || method_exists($handler, 'renderable'))) {
            return;
        }
        $handler->renderable(static function (Throwable $error, Request $request): ?JsonResponse {
            if (!$request->routeIs('idp.*')) {
                return null;
            }
            [$code, $status] = match (true) {
                $error instanceof IdentityProblem => [$error->errorCode, $error->status],
                $error instanceof ValidationException => ['validation_failed', 422],
                $error instanceof PDOException, $error instanceof \RedisException,
                $error instanceof \Predis\Connection\ConnectionException => ['identity_proof_unavailable', 503],
                default => [null, 0],
            };
            if ($code === null) {
                return null;
            }
            if ($status === 503 || in_array($code, ['unauthenticated', 'identity_revoked', 'token_reuse_detected'], true)) {
                IdentityAuthBindings::clearSession($request);
            }
            $response = self::problem($code, $status);
            if ($status === 503) {
                $response->headers->clearCookie((string) config('session.cookie'), '/', config('session.domain'), true, true, 'lax');
            }

            return $response;
        });
    }

    public static function problem(string $code, int $status): JsonResponse
    {
        return response()->json([
            'type' => 'urn:flexcrm:error:'.$code,
            'title' => ucfirst(str_replace('_', ' ', $code)),
            'status' => $status,
            'error_code' => $code,
        ], $status, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store']);
    }
}
