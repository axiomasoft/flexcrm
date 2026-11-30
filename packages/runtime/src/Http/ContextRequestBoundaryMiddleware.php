<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Http;

use Closure;
use FlexChassis\Runtime\Tenancy\RecoveryGenerationFence;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Throwable;

final readonly class ContextRequestBoundaryMiddleware
{
    public function __construct(private ContextRequestBoundary $boundary, private ExceptionHandler $exceptions) {}

    public function send(Request $request, Kernel $kernel): void
    {
        try {
            $this->boundary->send($request, $kernel);
        } catch (RecoveryGenerationFence $failure) {
            if (headers_sent()) {
                throw $failure;
            }
            $failure->render()->send();
        } catch (ContextDenied | ScopeRequired $failure) {
            if (headers_sent()) {
                throw $failure;
            }
            new JsonResponse(['code' => 'TENANT_CONTEXT_DENIED'], 403)->send();
        } catch (BindingMismatch | StaleIncarnation | StaleRoute | ContextUnavailable $failure) {
            if (headers_sent()) {
                throw $failure;
            }
            new JsonResponse(['code' => 'TENANT_BINDING_UNAVAILABLE'], 503)->send();
        } catch (Throwable $failure) {
            if (headers_sent()) {
                throw $failure;
            }
            $this->exceptions->report($failure);
            $this->exceptions->render($request, $failure)->send();
        }
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->getPathInfo(), ['/up', '/ready'], true) && in_array($request->method(), ['GET', 'HEAD'], true)) {
            return $next($request);
        }

        // Laravel's front controller sends after handle() returns. Defer the
        // application pipeline as well, so streaming stays within that same frame.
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
                throw new \LogicException('The HTTP pipeline already has an application.');
            }
        };

        return new class($this, $request, $pipeline) extends Response {
            public function __construct(
                private readonly ContextRequestBoundaryMiddleware $boundary,
                private readonly Request $request,
                private readonly Kernel $pipeline,
            ) {
                parent::__construct();
            }

            private bool $sent = false;

            public function send(bool $flush = true): static
            {
                if (!$this->sent) {
                    $this->sent = true;
                    $this->boundary->send($this->request, $this->pipeline);
                }

                return $this;
            }
        };
    }
}
