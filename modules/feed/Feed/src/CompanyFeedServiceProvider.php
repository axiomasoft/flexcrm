<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed;

use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\Feed\Application\Ports\{ActivityStream, AnnouncementTargets, FeedActivityAccess, FeedEntitlements, FeedEvents, FeedIdGenerator, FeedPublication, FeedTransaction, PollKeyCipher, Polls, ReminderWakeup};
use FlexCrm\Modules\Feed\Contracts\{CompanyFeedStore, FeedGroupStorage, FeedStreamQuery};
use FlexCrm\Modules\Feed\Domain\Contracts\FeedSubjectErasure;
use FlexCrm\Modules\Feed\Infrastructure\{FeedTariffs, LaravelPollKeyCipher, UuidV7Generator};
use FlexCrm\Modules\Feed\Infrastructure\Erasure\LocalFeedSubjectErasure;
use FlexCrm\Modules\Feed\Infrastructure\Outbox\{FeedEventConsumer, FeedPublicationWorker, FeedWorker};
use FlexCrm\Modules\Feed\Infrastructure\Repositories\{FeedDatabase, PgActivityStream, PgAnnouncementTargets, PgFeedEvents, PgFeedPublication, PgFeedStream, PgPolls, PgPostPublishIntentRepository, ResolvePostSubjectsRepository};
use FlexCrm\Modules\Feed\Infrastructure\SocKit\{FeedGroupRepository, FeedPublicationMissingReceiptPolicy, PublicationSnapshotCipher, SocKitActionAuthorizer, SocKitPostStore, TariffGatedActionAuthorizer};
use FlexCrm\Modules\Feed\Infrastructure\Wire\{EnsurePostChannelClient, FeedWireClient, ReadSubjectVisibilityClient, ResolveFilesPointerClient, WireActivityAccess, WireReminderWakeups};
use FlexCrm\Modules\Feed\Presentation\Console\{CloseFeedPollsCommand, ConsumeFeedEventsCommand, FeedWorkerSchedule, PublishPendingPostsCommand, SocKitGateCheckCommand};
use FlexCrm\Modules\Feed\Presentation\Http\{FeedProblemResponse, FeedRoutes};
use FlexCrm\Modules\Feed\Infrastructure\SocKit\FeedMutationAuthorityFence;
use FlexCrm\Modules\Feed\Presentation\Wire\ApplyProjectFenceHandler;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\DatabaseManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Operations\Contracts\MutationAuthorityFence;

final class CompanyFeedServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(MutationAuthorityFence::class, FeedMutationAuthorityFence::class);
        $this->app->bind(SocKitActionAuthorizer::class);
        $this->app->bind(ActionAuthorizer::class, TariffGatedActionAuthorizer::class);
        $this->app->make('config')->set('sockit.resolvers.authorizer', TariffGatedActionAuthorizer::class);

        $this->app->when(FeedWorker::class)->needs(ConsumerHandlerInterface::class)->give(FeedEventConsumer::class);
        $this->app->singleton(FeedDatabase::class);
        $this->app->alias(FeedDatabase::class, FeedTransaction::class);
        $this->app->singleton(FeedPublicationMissingReceiptPolicy::class);
        $this->app->singleton(PublicationSnapshotCipher::class, static fn (): PublicationSnapshotCipher => PublicationSnapshotCipher::fromEnvironment());
        $this->app->singleton(PgPostPublishIntentRepository::class);
        $this->app->singleton(ResolvePostSubjectsRepository::class);
        $this->app->singleton(FeedPublicationWorker::class);
        $this->app->singleton(ResolveFilesPointerClient::class);
        $this->app->singleton(ReadSubjectVisibilityClient::class);
        $this->app->singleton(EnsurePostChannelClient::class);
        $this->app->singleton(FeedWireClient::class, static fn ($app): FeedWireClient =>
            FeedWireClient::fromEnvironment($app->make(DatabaseManager::class)));
        $this->app->bindIf(FeedSubjectErasure::class, static fn ($app): FeedSubjectErasure =>
            new LocalFeedSubjectErasure($app->make(DatabaseManager::class)->connection('pgsql')));
        foreach ([
            CompanyFeedStore::class => SocKitPostStore::class,
            FeedPublication::class => PgFeedPublication::class,
            FeedStreamQuery::class => PgFeedStream::class,
            AnnouncementTargets::class => PgAnnouncementTargets::class,
            FeedGroupStorage::class => FeedGroupRepository::class,
            FeedEvents::class => PgFeedEvents::class,
            Polls::class => PgPolls::class,
            PollKeyCipher::class => LaravelPollKeyCipher::class,
            ActivityStream::class => PgActivityStream::class,
            FeedActivityAccess::class => WireActivityAccess::class,
            ReminderWakeup::class => WireReminderWakeups::class,
            FeedEntitlements::class => FeedTariffs::class,
            FeedIdGenerator::class => UuidV7Generator::class,
        ] as $contract => $concrete) {
            $this->app->bindIf($contract, $concrete);
        }
        $this->callAfterResolving(ExceptionHandler::class, FeedProblemResponse::register(...));
        $this->callAfterResolving(Schedule::class, FeedWorkerSchedule::register(...));
    }

    public function boot(Router $router): void
    {
        $this->registerRoutes($router);
        if ($this->app->runningInConsole()) {
            $this->commands([SocKitGateCheckCommand::class, ConsumeFeedEventsCommand::class, CloseFeedPollsCommand::class, PublishPendingPostsCommand::class]);
        }
    }

    private function registerRoutes(Router $router): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }
        FeedRoutes::register($router);
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->getByName('feed.posts.store')->middleware(FeedMutationAuthorityFence::class);
        foreach (FeedModuleManifest::PROJECT_WIRE_ROUTES as $path => $operation) {
            $router->post($path, ApplyProjectFenceHandler::class)->name($operation);
        }
    }
}
