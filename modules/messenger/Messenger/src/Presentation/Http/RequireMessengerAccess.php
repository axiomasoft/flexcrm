<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http;

use Closure;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireMessengerAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->attributes->get(MessengerAccess::class) instanceof MessengerAccess) {
            return MessengerProblemResponse::render(
                new DomainProblem(ProblemCategory::Authorization, 'messenger.access_denied', 'Messenger access denied.'),
                $request,
            );
        }

        return $next($request);
    }
}
