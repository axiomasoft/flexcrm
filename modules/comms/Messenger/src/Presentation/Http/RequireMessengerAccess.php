<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http;

use Closure;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireMessengerAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->attributes->get(MessengerAccess::class) instanceof MessengerAccess) {
            return MessengerProblemResponse::render(new MessengerProblem(403, 'messenger_access_denied'));
        }

        return $next($request);
    }
}
