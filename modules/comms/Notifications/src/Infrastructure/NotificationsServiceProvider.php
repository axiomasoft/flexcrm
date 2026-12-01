<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure;

use FlexCrm\Modules\Notifications\Application\Ports\{ChannelVersions, NotificationEventStore, Notifications, RealtimeChannelResources, RealtimeIntents, RealtimeSessions};
use FlexCrm\Modules\Notifications\Contracts\RealtimePublisherPort;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\{ReverbRealtimePublisher, SignedInConnections, TenantPusherEvents};
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\{PgChannelVersions, PgNotificationEvents, PgNotifications, PgRealtimeChannelResources, PgRealtimeIntents, RedisRealtimeSessions};
use FlexCrm\Modules\Notifications\Presentation\Console\NotificationWorkerCommands;
use FlexCrm\Modules\Notifications\Presentation\Http\{DispatchNotificationBatchController, NotificationController};
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\EventHandler;

final class NotificationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([
            ChannelVersions::class => PgChannelVersions::class,
            NotificationEventStore::class => PgNotificationEvents::class,
            RealtimeChannelResources::class => PgRealtimeChannelResources::class,
            Notifications::class => PgNotifications::class,
            RealtimeIntents::class => PgRealtimeIntents::class,
            RealtimeSessions::class => RedisRealtimeSessions::class,
            RealtimePublisherPort::class => ReverbRealtimePublisher::class,
            EventHandler::class => TenantPusherEvents::class,
        ] as $port => $adapter) {
            $this->app->singletonIf($port, $adapter);
        }
        $this->app->singleton(SignedInConnections::class);
        $this->app->alias(SignedInConnections::class, ChannelManager::class);
        $this->callAfterResolving(Schedule::class, NotificationWorkerCommands::schedule(...));
        $this->app->booting(function (): void {
            $config = $this->app->make('config');
            $redis = $config->get('reverb.servers.reverb.scaling.server');
            $redis['read_timeout'] = 1;
            $config->set('database.redis.reverb_state', $redis);
        });
    }

    public function boot(Router $router): void
    {
        if ($this->app->runningInConsole()) {
            NotificationWorkerCommands::register();
        }
        if (!$this->app->routesAreCached()) {
            $router->post(DispatchNotificationBatchController::PATH, DispatchNotificationBatchController::class)->middleware('api');
            $router->prefix('api/v1/notifications')->middleware('api')->group(static function (Router $router): void {
                $router->get('/', [NotificationController::class, 'index']);
                $router->post('/{id}/read', [NotificationController::class, 'read'])->whereUuid('id');
                $router->post('/read-all', [NotificationController::class, 'readAll']);
                $router->get('/preferences', [NotificationController::class, 'preferences']);
                $router->put('/preferences', [NotificationController::class, 'updatePreferences']);
            });
        }
    }
}
