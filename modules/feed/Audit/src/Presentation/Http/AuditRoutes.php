<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Http;

use Illuminate\Routing\Router;

final class AuditRoutes
{
    public static function register(Router $router): void
    {
        $router->post('/internal/v1/audit/events/record', AppendAuditWireController::class)
            ->name('audit.events.record');
        $router->post('/internal/v1/comms/append-audit-record', AppendAuditWireController::class)
            ->name('comms.append_audit_record');

        $router->group(['prefix' => 'api/v1/audit', 'middleware' => ['api', RequireActiveAuditRole::class]], static function (Router $router): void {
            $router->get('/events', [AuditEventsController::class, 'index'])->name('audit.events.index');
            $router->get('/events/{id}/proof', [AuditEventsController::class, 'proof'])->name('audit.events.proof');
            $router->post('/exports', [AuditEventsController::class, 'export'])->name('audit.exports.store');
        });
    }
}
