<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Providers;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Sales\Application\Activity\Ports\ActivityRepository;
use FlexCrm\Modules\Sales\Application\Analytics\Ports\{ActivityRollup, AnalyticsRepository};
use FlexCrm\Modules\Sales\Application\Conversation\Ports\ConversationRepository;
use FlexCrm\Modules\Sales\Application\Health\Ports\AccountHealthRepository;
use FlexCrm\Modules\Sales\Application\Ports\InboundConversationResolution;
use FlexCrm\Modules\Sales\Application\Timeline\Ports\{TimelineReader, TimelineRelatedRecords};
use FlexCrm\Modules\Sales\Application\Wakeups\Ports\{CrmWakeupRepository, RelationsSweep};
use FlexCrm\Modules\Sales\Application\Wakeups\Services\CrmWakeupHandlerFactory;
use FlexCrm\Modules\Sales\Contracts\MeetingActivitySync;
use FlexCrm\Modules\Sales\Contracts\TimelineWriter;
use FlexCrm\Modules\Sales\Infrastructure\Consumers\{ConsumeTimelineEventsCommand, PgInboundConversationResolution};
use FlexCrm\Modules\Sales\Infrastructure\Partitions\DetachTimelinePartitionsCommand;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories as Pg;
use FlexCrm\Modules\Sales\Presentation\Wire\{CrmWireEndpointController, CrmWireOperationCatalog};
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class CrmTimelineServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([
            TimelineWriter::class => Pg\TimelineWriter::class,
            MeetingActivitySync::class => Pg\PgMeetingActivityRepository::class,
            TimelineReader::class => Pg\PgTimelineReader::class,
            TimelineRelatedRecords::class => Pg\PgTimelineRelatedRecords::class,
            ActivityRepository::class => Pg\PgActivityRepository::class,
            ActivityRollup::class => Pg\PgActivityRollups::class,
            ConversationRepository::class => Pg\PgConversationRepository::class,
            AnalyticsRepository::class => Pg\PgCrmAnalyticsRepository::class,
            AccountHealthRepository::class => Pg\PgAccountHealthRepository::class,
            CrmWakeupRepository::class => Pg\PgCrmWakeupRepository::class,
            RelationsSweep::class => Pg\PgRelationsSweepRepository::class,
            InboundConversationResolution::class => PgInboundConversationResolution::class,
        ] as $port => $repository) {
            $this->app->bind($port, $repository);
        }

        $this->registerCrmWakeupHandlers();
        $this->app->extend('crm.tenancy.http_admission', static fn (callable $admit, Application $app): callable =>
            static fn (Request $request) => self::admitWireRequest($request, $admit, $app));
    }

    private function registerCrmWakeupHandlers(): void
    {
        foreach (WakeupTypeRegistry::cases() as $type) {
            if (str_starts_with($type->value, 'crm.')) {
                $this->app->bind($type->value, static fn (Application $app) => $app->make(CrmWakeupHandlerFactory::class)->make($type));
                $this->app->tag($type->value, 'crm.tasks.wakeup_handlers');
            }
        }
    }

    private static function admitWireRequest(Request $request, callable $admit, Application $app): mixed
    {
        if ($request->isMethod('POST') && $app->make(CrmWireOperationCatalog::class)->operation($request->getPathInfo()) !== null) {
            return $app->make(CrmWireEndpointController::class)->admit($request);
        }

        return $admit($request);
    }

    public function boot(TenantSqlGuard $guard): void
    {
        foreach ([
            'crm_timeline', 'crm_timeline_targets', 'crm_activities', 'crm_activity_targets', 'crm_conversations',
            'crm_routing_cursors', 'crm_activity_rollups', 'crm_deal_metrics_daily', 'crm_owner_pipeline_daily',
            'crm_conversion_funnel_daily', 'crm_rotten_queue', 'crm_forecast_rollup', 'crm_health_overrides', 'crm_account_health',
        ] as $table) {
            $guard->register('tenant', 'crm', $table, 'company_id');
        }
        $this->commands([ConsumeTimelineEventsCommand::class, DetachTimelinePartitionsCommand::class]);
        $this->loadRoutesFrom(__DIR__.'/../../Application/Timeline/routes.php');
        $this->registerWireRoutes();
    }

    private function registerWireRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }
        foreach ($this->app->make(CrmWireOperationCatalog::class)->operations() as $operation) {
            Route::post($operation->path, CrmWireEndpointController::class)->name($operation->name);
        }
    }
}
