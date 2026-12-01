<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class RequireFilesReviewRoute
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('vaulter.v1.review.*')) {
            throw new NotFoundHttpException();
        }

        return $next($request);
    }
}
