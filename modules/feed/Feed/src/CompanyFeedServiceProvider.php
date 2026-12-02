<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed;

use FlexChassis\Kernel\Ports\McpToolPort;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\Feed\Infrastructure\Outbox\{FeedEventConsumer, FeedWorker};
use FlexCrm\Modules\Feed\Application\Ports\{
    ActivityStream, AnnouncementTargets, FeedActivityAccess, FeedEntitlements, FeedEvents,
    FeedIdGenerator, FeedPublication, FeedTransaction, PollKeyCipher, Polls, ReminderWakeupPort,
};
use FlexCrm\Modules\Feed\Contracts\{CompanyFeedStorePort, FeedGroupStoragePort, FeedStreamQueryPort};
use FlexCrm\Modules\Feed\Infrastructure\{FeedTariffs, LaravelPollKeyCipher, UuidV7Generator};
use FlexCrm\Modules\Feed\Infrastructure\ChatomFeed\ChatomFeedStore;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\{
    FeedDatabase, PgActivityStream, PgAnnouncementTargets, PgFeedEvents,
    PgFeedPublication, PgFeedStream, PgPolls,
};
use FlexCrm\Modules\Feed\Infrastructure\SocKit\FeedGroupRepository;
use FlexCrm\Modules\Feed\Infrastructure\Wire\{FeedWireClient, WireActivityAccess, WireReminderWakeups};
use FlexCrm\Modules\Feed\Presentation\Console\{
    CloseFeedPollsCommand, ConsumeFeedEventsCommand, FeedWorkerSchedule, SocKitGateCheckCommand,
};
use FlexCrm\Modules\Feed\Presentation\Http\{FeedProblemResponse, FeedRoutes};
use FlexCrm\Modules\Feed\Presentation\Mcp\{CreatePollTool, PollResultsTool};
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\DatabaseManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class CompanyFeedServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->when(FeedWorker::class)->needs(ConsumerHandlerInterface::class)->give(FeedEventConsumer::class);
        $this->app->singleton(FeedDatabase::class);
        $this->app->alias(FeedDatabase::class, FeedTransaction::class);
        $this->app->singleton(FeedWireClient::class, static fn ($app): FeedWireClient =>
            FeedWireClient::fromEnvironment($app->make(DatabaseManager::class)));
        foreach ([
            CompanyFeedStorePort::class => ChatomFeedStore::class,
            FeedPublication::class => PgFeedPublication::class,
            FeedStreamQueryPort::class => PgFeedStream::class,
            AnnouncementTargets::class => PgAnnouncementTargets::class,
            FeedGroupStoragePort::class => FeedGroupRepository::class,
            FeedEvents::class => PgFeedEvents::class,
            Polls::class => PgPolls::class,
            PollKeyCipher::class => LaravelPollKeyCipher::class,
            ActivityStream::class => PgActivityStream::class,
            FeedActivityAccess::class => WireActivityAccess::class,
            ReminderWakeupPort::class => WireReminderWakeups::class,
            FeedEntitlements::class => FeedTariffs::class,
            FeedIdGenerator::class => UuidV7Generator::class,
        ] as $contract => $concrete) {
            $this->app->bindIf($contract, $concrete);
        }
        $this->app->tag([CreatePollTool::class, PollResultsTool::class], McpToolPort::class);
        $this->callAfterResolving(ExceptionHandler::class, FeedProblemResponse::register(...));
        $this->callAfterResolving(Schedule::class, FeedWorkerSchedule::register(...));
    }

    public function boot(Router $router): void
    {
        if (!$this->app->routesAreCached()) {
            FeedRoutes::register($router);
        }
        if ($this->app->runningInConsole()) {
            $this->commands([SocKitGateCheckCommand::class, ConsumeFeedEventsCommand::class, CloseFeedPollsCommand::class]);
        }
    }
}
