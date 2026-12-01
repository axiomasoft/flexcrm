<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RejectLegacyCollaborationToken
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->routeIs('vaulter.v1.documents.collaboration.session'), 404);

        return $next($request);
    }
}
