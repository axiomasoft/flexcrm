<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Repositories\ReviewJournalSettlement;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubCommandController;
use Vaulter\Collaboration\Http\Middleware\ResolveCollaborationCall;

final readonly class SettleReviewJournalCommands
{
    public function __construct(private HubCommandController $controller, private Container $app) {}

    public function __invoke(Request $request): JsonResponse
    {
        $response = ($this->controller)($request);
        if ($response->isSuccessful() && $request->routeIs('vaulter.v1.collaboration.hub.commands.settle')
            && $request->input('kind') !== 'seed') {
            // HubCollaborationDispatch still holds the verified tenant and document transaction here.
            $this->app->make(ReviewJournalSettlement::class)->settle(
                ResolveCollaborationCall::call($request), $response->getData(true),
            );
        }

        return $response;
    }
}
