<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Http;

use Closure;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Tenant\Laravel\Http\ContextRequestBoundary;

final readonly class FilesStreamBoundary
{
    public function __construct(private Container $app) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->app->bound(ContextRequestBoundary::class)) {
            throw new ServiceUnavailableHttpException(null, 'Files request admission is unavailable.');
        }

        return $this->app->make(ContextRequestBoundaryMiddleware::class)->handle($request, $next);
    }
}
