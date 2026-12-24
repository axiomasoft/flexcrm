<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure;

use FlexCrm\Modules\Notifications\Application\Ports\{ChannelVersions, NotificationEventStore, Notifications, RealtimeChannelResources, RealtimeIntents, RealtimeSessions};
use FlexCrm\Modules\Notifications\Application\Services\NotificationDeliveryPolicy;
use FlexCrm\Modules\Notifications\Contracts\{DigestMailer, RealtimeBroker};
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\{ReverbPubSubIncomingMessageHandler, ReverbRealtimePublisher, SignedInConnections, TenantPusherEvents};
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\{PgChannelVersions, PgNotificationEvents, PgNotifications, PgRealtimeChannelResources, PgRealtimeIntents, RedisRealtimeSessions};
use FlexCrm\Modules\Notifications\Presentation\Console\NotificationWorkerCommands;
use FlexCrm\Modules\Notifications\NotificationsModuleManifest;
use FlexCrm\Modules\Notifications\Presentation\Http\NotificationController;
use FlexCrm\Modules\Notifications\Presentation\Wire\NotificationDispatchWireController;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\EventHandler;
use Laravel\Reverb\Servers\Reverb\Contracts\PubSubIncomingMessageHandler;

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
            RealtimeBroker::class => ReverbRealtimePublisher::class,
            EventHandler::class => TenantPusherEvents::class,
            PubSubIncomingMessageHandler::class => ReverbPubSubIncomingMessageHandler::class,
        ] as $port => $adapter) {
            $this->app->singletonIf($port, $adapter);
        }
        $this->app->singleton(NotificationProcessScope::class);
        $this->app->singleton(NotificationDeliveryPolicy::class, static fn ($app) => new NotificationDeliveryPolicy($app->bound(DigestMailer::class)));
        $this->app->singleton(SignedInConnections::class);
        $this->app->alias(SignedInConnections::class, ChannelManager::class);
        $this->callAfterResolving(Schedule::class, NotificationWorkerCommands::schedule(...));

    }

    public function boot(Router $router): void
    {
        if ($this->app->runningInConsole()) {
            NotificationWorkerCommands::register();
        }
        if (!$this->app->routesAreCached()) {
            self::registerRoutes($router);
        }
    }

    private static function registerRoutes(Router $router): void
    {
        $router->post(NotificationDispatchWireController::PATH, NotificationDispatchWireController::class);
        $router->prefix('api/v1/notifications')->middleware('api')->group(static function (Router $router): void {
            $router->get('/', [NotificationController::class, 'index']);
            $router->get('/{id}/open', [NotificationController::class, 'open'])->whereUuid('id');
            $router->post('/{id}/read', [NotificationController::class, 'read'])->whereUuid('id');
            $router->post('/read-all', [NotificationController::class, 'readAll']);
            self::registerPreferenceRoutes($router);
        });
    }

    private static function registerPreferenceRoutes(Router $router): void
    {
        foreach (NotificationsModuleManifest::preferenceRoutes() as [$method, $path, $handler]) {
            $route = $router->match([$method], $path, [NotificationController::class, $handler]);
            if ($handler === 'testStatus') {
                $route->whereUuid('operationId');
            }
        }
    }
}
