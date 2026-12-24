<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger;

use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\Messenger\Application\Actions\FreezeHoldingDirectsAction;
use FlexCrm\Modules\Messenger\Application\Ports\AgentReplyRetention;
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\MessageIndex;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\RecipientDirectory;
use FlexCrm\Modules\Messenger\Domain\HoldingDirectPolicyDowngraded;
use FlexCrm\Modules\Messenger\Infrastructure\Chatom\ChatomBindings;
use FlexCrm\Modules\Messenger\Infrastructure\Media\AttachmentBindings;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\PgAgentReplyRetention;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\PgChannelRepository;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\PgMessageIndex;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\PgMessengerTransaction;
use FlexCrm\Modules\Messenger\Infrastructure\VerifiedRecipientDirectory;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\ReadProjectWriteScopeClient;
use FlexCrm\Modules\Messenger\Presentation\Http\MessengerProblemResponse;
use FlexCrm\Modules\Messenger\Presentation\Http\MessengerRoutes;
use FlexCrm\Modules\Messenger\Presentation\Wire\ApplyProjectFenceHandler;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class MessengerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make('config')->set('packman.schema.auto_load_migrations', false);
        $this->app->booting(static fn () => config()->set('packman.schema.auto_load_migrations', false));

        ChatomBindings::register($this->app);
        AttachmentBindings::register($this->app);
        $this->callAfterResolving(ExceptionHandler::class, MessengerProblemResponse::register(...));
        $this->app->singleton(MessengerTransaction::class, PgMessengerTransaction::class);
        $this->app->bind(ReadProjectWriteScopeClient::class, static fn ($app) => ReadProjectWriteScopeClient::fromEnvironment(
            $app->make('db'), $app->make('config')->get('messenger.wire_key_directory'),
        ));
        $this->app->singleton(ChannelRepository::class, PgChannelRepository::class);
        $this->app->singleton(MessageIndex::class, PgMessageIndex::class);
        $this->app->singleton(AgentReplyRetention::class, PgAgentReplyRetention::class);
        $this->app->bindIf(RecipientDirectory::class, VerifiedRecipientDirectory::class);
    }

    public function boot(Router $router, QueueRegistry $queue, Dispatcher $events): void
    {
        AttachmentBindings::registerQueue($queue, $this->app);
        $events->listen(HoldingDirectPolicyDowngraded::class, FreezeHoldingDirectsAction::class);
        $this->registerRoutes($router);
    }

    private function registerRoutes(Router $router): void
    {
        if (!$this->app instanceof Application) {
            return;
        }
        $this->registerUncachedRoutes($router);
    }

    private function registerUncachedRoutes(Router $router): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }
        MessengerRoutes::register($router);
        foreach (MessengerModuleManifest::PROJECT_WIRE_ROUTES as $path => $operation) {
            $router->post($path, ApplyProjectFenceHandler::class)->name($operation);
        }
    }
}
