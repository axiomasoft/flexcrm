<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\VaulterSheetProjectionPublisher;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\SheetScopeContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Throwable;
use Vaulter\Documents\Events\Documents\DocumentContentUpdated;
use Vaulter\Documents\Events\Revisions\DocumentRestored;
use Vaulter\Sheets\Data\WorkbookProblem;
use Vaulter\Sheets\Projections\PublishCellProjection;
use Vaulter\Sheets\Types\SpreadsheetDocumentType;

use function Illuminate\Support\defer;

final class DeferWorkbookProjection
{
    public static function register(Application $app, Dispatcher $dispatcher): void
    {
        foreach ([DocumentContentUpdated::class, DocumentRestored::class] as $eventType) {
            $listeners = $dispatcher->getRawListeners()[$eventType] ?? [];
            if (!in_array(PublishCellProjection::class, $listeners, true)) {
                continue;
            }

            // Vaulter dispatches inside Laravel's commit callback before the tenant frame unwinds.
            $dispatcher->forget($eventType);
            foreach ($listeners as $listener) {
                if ($listener !== PublishCellProjection::class) {
                    $dispatcher->listen($eventType, $listener);
                }
            }
            $dispatcher->listen($eventType, static fn (DocumentContentUpdated|DocumentRestored $event) => self::schedule($app, $event));
        }
    }

    private static function schedule(Application $app, DocumentContentUpdated|DocumentRestored $event): void
    {
        if ($event->version->type !== SpreadsheetDocumentType::KEY) {
            return;
        }
        $request = $app->make(Request::class);
        $scope = self::resolveScope($request);
        if ($scope === null) {
            return;
        }

        defer(static function () use ($app, $scope, $event): void {
            try {
                $app->make(VaulterSheetProjectionPublisher::class)
                    ->publish($scope, $event->node->id, $event->epoch, $event->stateVersion);
            } catch (Throwable $failure) {
                // The committed document event remains available to the durable consumer.
                report($failure);
            }
        })->always();
    }

    private static function resolveScope(Request $request): ?ScopeContext
    {
        if ($request->attributes->get(SheetsRealtimeAdmission::VERIFIED_REALTIME_SCOPE) === true) {
            $scope = $request->attributes->get(ScopeContext::class);

            return $scope instanceof ScopeContext && $scope->verifyBinding && $scope->binding !== null && !$scope->scopeMode->isSystem()
                ? $scope
                : null;
        }

        try {
            return SheetScopeContext::resolve($request);
        } catch (WorkbookProblem) {
            return null;
        }
    }
}
