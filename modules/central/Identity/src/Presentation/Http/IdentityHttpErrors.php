<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Presentation\Http;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexCrm\Modules\Identity\Infrastructure\IdentityAuthBindings;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class IdentityHttpErrors
{
    public static function register(ExceptionHandler $handler): void
    {
        if ($handler instanceof Handler || method_exists($handler, 'dontReport')) {
            $handler->dontReport([DomainProblem::class]);
        }
        if (!($handler instanceof Handler || method_exists($handler, 'renderable'))) {
            return;
        }
        $handler->renderable(static function (Throwable $error, Request $request): ?Response {
            if (!$request->routeIs('idp.*')) {
                return null;
            }
            $problem = match (true) {
                $error instanceof DomainProblem => $error,
                $error instanceof ValidationException => IdentityProblems::validationFailed(),
                $error instanceof PDOException, $error instanceof \RedisException,
                $error instanceof \Predis\Connection\ConnectionException => IdentityProblems::proofUnavailable(),
                default => null,
            };
            if ($problem === null) {
                return null;
            }
            $status = $problem->httpStatus();
            $code = $problem->legacyV1Code() ?? $problem->errorCode;
            if ($status === 503 || in_array($code, ['unauthenticated', 'identity_revoked', 'token_reuse_detected', 'identity.unauthenticated', 'identity.revoked', 'identity.token_reuse_detected'], true)) {
                IdentityAuthBindings::clearSession($request);
            }
            $projector = new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:'));
            $trace = $request->headers->get('traceparent');
            $traceId = is_string($trace) && preg_match('/\A00-([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}\z/', $trace, $m) === 1
                ? $m[1]
                : bin2hex(random_bytes(16));
            $response = $projector->toRestResponse($problem, $traceId, $request->getPathInfo());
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
