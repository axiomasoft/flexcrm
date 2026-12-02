<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Http;

use Closure;
use FlexChassis\Runtime\Tenancy\RecoveryGenerationFence;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextRestoreFailed;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\Runtime\FrameLeak;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Exceptions\TenantFailure;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Throwable;

final readonly class ContextRequestBoundaryMiddleware
{
    public function __construct(
        private ContextRequestBoundary $boundary,
        private string $problemTypePrefix = 'urn:app:error:',
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (
            in_array($request->getPathInfo(), ['/up', '/ready'], true)
            && in_array($request->method(), ['GET', 'HEAD'], true)
        ) {
            return $next($request);
        }

        $pipeline = new class($next) implements Kernel {
            public function __construct(private readonly Closure $next) {}

            public function handle($request): Response
            {
                return ($this->next)($request);
            }

            public function bootstrap(): void {}

            public function terminate($request, $response): void {}

            public function getApplication(): never
            {
                throw new LogicException('The HTTP pipeline already has an application.');
            }
        };

        try {
            // Synchronous execution inside TenantRuntime::run(): returns the REAL Response
            // to outer middleware (CORS, OTel, security headers, HTTP tests).
            return $this->boundary->handle($request, $pipeline);
        } catch (RuntimePoisoned|FrameLeak|ContextRestoreFailed $failure) {
            throw $failure;
        } catch (TenantFailure $failure) {
            $problem = self::renderTenancyFailure($failure, $request, $this->problemTypePrefix);
            if ($problem !== null) {
                return $problem;
            }

            // Raised by ContextRequestBoundary::handle() if a controller attempts to return
            // an unmanaged StreamedResponse/BinaryFileResponse that would escape the tenant frame.
            return self::problem(
                $request,
                $this->problemTypePrefix,
                'streaming_response_requires_detached_transfer',
                'Streaming response not permitted inside tenant frame',
                500,
                'Streaming downloads must release the tenant frame via presigned redirect or X-Accel-Redirect.',
                retryable: false,
            );
        }
    }

    public static function registerExceptionRenderer(
        ExceptionHandler $handler,
        string $problemTypePrefix = 'urn:app:error:',
    ): void {
        if (!($handler instanceof Handler || method_exists($handler, 'renderable'))) {
            return;
        }

        $handler->renderable(static fn (
            RecoveryGenerationFence|ContextDenied|ScopeRequired|BindingMismatch|StaleIncarnation|StaleRoute|ContextUnavailable $failure,
            Request $request,
        ): ?JsonResponse => self::renderTenancyFailure($failure, $request, $problemTypePrefix));
    }

    public static function renderTenancyFailure(
        Throwable $failure,
        ?Request $request = null,
        string $problemTypePrefix = 'urn:app:error:',
    ): ?JsonResponse {
        return match (true) {
            $failure instanceof RecoveryGenerationFence => self::problem(
                $request,
                $problemTypePrefix,
                'fenced_recovery_generation',
                'Fenced recovery generation',
                503,
                'Tenant database recovery generation is fenced; retry after route refresh.',
                retryable: true,
            ),
            $failure instanceof ContextDenied, $failure instanceof ScopeRequired => self::problem(
                $request,
                $problemTypePrefix,
                'tenant_context_denied',
                'Tenant context denied',
                403,
                'A valid tenant isolation context is required for this request.',
                retryable: false,
            ),
            $failure instanceof BindingMismatch,
            $failure instanceof StaleIncarnation,
            $failure instanceof StaleRoute,
            $failure instanceof ContextUnavailable => self::problem(
                $request,
                $problemTypePrefix,
                'tenant_binding_unavailable',
                'Tenant binding unavailable',
                503,
                'Tenant routing or database binding could not be verified.',
                retryable: true,
            ),
            default => null,
        };
    }

    public static function problem(
        ?Request $request,
        string $typePrefix,
        string $errorCode,
        string $title,
        int $status,
        string $detail,
        bool $retryable,
    ): JsonResponse {
        $traceparent = $request?->header('Traceparent');
        $traceId = is_string($traceparent) && preg_match('/\A00-(?!0{32}-)([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}\z/', $traceparent, $m) === 1
            ? $m[1]
            : bin2hex(random_bytes(16));

        return new JsonResponse(
            data: [
                'type' => $typePrefix.$errorCode,
                'title' => $title,
                'status' => $status,
                'detail' => $detail,
                'error_code' => $errorCode,
                'retryable' => $retryable,
                'trace_id' => $traceId,
            ],
            status: $status,
            headers: [
                'Content-Type' => 'application/problem+json',
                'Cache-Control' => 'no-store',
            ],
        );
    }
}
