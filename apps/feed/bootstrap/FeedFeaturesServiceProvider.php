<?php

declare(strict_types=1);

namespace FlexCrm\Feed;

use Chatom\Spaces\Contracts\TenantContext;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexChassis\Runtime\Bootstrap\CellRuntimeBindings;
use FlexCrm\Modules\Audit\Domain\AuditScope;
use FlexCrm\Modules\Feed\Infrastructure\Outbox\{FeedEventConsumer, FeedWorker};
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use FlexCrm\Modules\Messenger\Infrastructure\Chatom\ChatomBindings;
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\KnowKitErasureReceiptConsumer;
use FlexCrm\Modules\Messenger\Infrastructure\Realtime\FlexCrmChannelNamer;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\PgMemberlessChat;
use FlexCrm\Modules\Messenger\Presentation\Http\MessengerProblemResponse;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Application\Ports\{NotificationEventStore, Notifications};
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Contracts\RealtimePublisherPort;
use FlexCrm\Modules\Notifications\Infrastructure\Outbox\{CommsEventConsumer, NotificationEvents};
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\ReverbRealtimePublisher;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\RedisRealtimeSessions;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\{PgNotificationEvents, PgNotifications};
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\ServiceProvider;

final class FeedFeaturesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        CellRuntimeBindings::register(
            $app,
            cell: 'comms',
            peers: [
                'ai' => (string) getenv('FLEXCRM_AI_WIRE_ORIGIN'),
                'files' => (string) getenv('FLEXCRM_FILES_WIRE_ORIGIN'),
            ],
            secretsDir: '/run/secrets/comms',
            wirePrefix: 'FlexCrm',
            cells: ['central', 'crm', 'files', 'comms', 'messenger', 'feed', 'ai'],
            controlPlaneCell: 'central',
            wireSignatureSuffix: 'Context-Sig',
            scopeIdClaim: 'company_id',
            scopeModeClaim: 'company_mode',
            gucPrefix: 'flexcrm',
            scopeGucNoun: 'company',
            searchPath: ['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp'],
            envPrefix: 'AUDIT_',
            scopeDeniedErrorCode: 'audit_scope_denied',
            assertScopeBound: AuditScope::requireBound(...),
            entitlementSignaturePrefix: 'flexcrm:entitlement_snapshot:v1:',
            allowedEntitlementKeys: [
                'comms.messenger.enabled', 'comms.voice_messages.enabled', 'comms.webhooks.enabled',
                'soc.feed.enabled', 'soc.announcements.requires_ack', 'soc.groups_max', 'soc.post_attachments_max',
                'soc.poll_options_max', 'soc.fanout_batch_size', 'audit.retention_days',
            ],
            uncachedEntitlementKeys: ['comms.webhooks.enabled'],
            entitlementSecretsDir: (string) (getenv('COMMS_ENTITLEMENT_KEY_DIR') ?: '/run/secrets/comms/entitlements'),
            wireSecretsDir: (string) (getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/comms/wire'),
        );
        $app->make('config')->set('packman.schema.auto_load_migrations', false);
        $app->booting(static fn () => config()->set('packman.schema.auto_load_migrations', false));
        ChatomBindings::register($app);
        $app->singleton(SpaceChatGateway::class, PgMemberlessChat::class);
        $app->singleton(NotificationEventStore::class, PgNotificationEvents::class);
        $app->singleton(Notifications::class, PgNotifications::class);
        $app->singleton(RealtimeSessions::class, RedisRealtimeSessions::class);
        $app->singleton(RealtimePublisherPort::class, ReverbRealtimePublisher::class);
        $app->singleton(RealtimeChannelNames::class, static fn ($app) =>
            new FlexCrmChannelNamer($app->make(TenantContext::class), static fn (): ?int => null));
        $this->callAfterResolving(ExceptionHandler::class, MessengerProblemResponse::register(...));
        // Drain deliveries already addressed to the legacy Comms consumer.
        $app->bind(CommsEventConsumer::class, static fn ($app) => new CommsEventConsumer(
            $app->make(NotificationEvents::class),
            $app->make(FeedEventConsumer::class),
            $app->make(KnowKitErasureReceiptConsumer::class),
        ));
        $app->when(FeedWorker::class)->needs(ConsumerHandlerInterface::class)->give(CommsEventConsumer::class);

        $app->tag([
            \FlexCrm\Modules\Feed\Infrastructure\Mcp\FeedMcpToolContributor::class,
            \FlexCrm\Modules\Audit\Infrastructure\Mcp\AuditMcpToolContributor::class,
        ], 'flexcrm.ai.mcp_tool_contributors');
        ErasureBindings::register($app);
    }
}
