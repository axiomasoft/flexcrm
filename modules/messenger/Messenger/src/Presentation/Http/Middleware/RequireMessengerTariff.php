<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Middleware;

use Closure;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use FlexCrm\Modules\Messenger\Domain\{MessengerAccess, MessengerProblem};
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class RequireMessengerTariff
{
    public function __construct(private ValidateTariffEntitlementStage $tariffs) {}

    public function handle(Request $request, Closure $next): Response
    {
        $access = $request->attributes->get(MessengerAccess::class);
        if (!$access instanceof MessengerAccess) {
            throw new MessengerProblem(403, 'messenger_access_denied');
        }
        $this->tariffs->requireFeature($access->scope->accountId, ValidateTariffEntitlementStage::MESSENGER);
        if ($request->routeIs('comms.attachments.store') && $request->boolean('voice')) {
            $this->tariffs->requireFeature($access->scope->accountId, ValidateTariffEntitlementStage::VOICE);
        }

        return $next($request);
    }
}
