<?php

declare(strict_types=1);

namespace FlexCrm\Feed;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexChassis\Runtime\Bootstrap\CellRuntimeBindings;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Wire\Client\WireClient;
use FlexCrm\Modules\Audit\Domain\AuditScope;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\OutboundWebhookBindings;
use FlexCrm\Modules\Feed\Infrastructure\Jobs\FeedAnnouncementFanoutJob;
use FlexCrm\Modules\Feed\Infrastructure\Outbox\{FeedEventConsumer, FeedWorker};
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

final class FeedFeaturesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        CellRuntimeBindings::register(
            $app,
            cell: 'feed',
            peers: [
                'crm' => (string) getenv('FLEXCRM_CRM_WIRE_ORIGIN'),
                'files' => (string) getenv('FLEXCRM_FILES_WIRE_ORIGIN'),
                'messenger' => (string) getenv('FLEXCRM_MESSENGER_WIRE_ORIGIN'),
                'ai' => (string) getenv('FLEXCRM_AI_WIRE_ORIGIN'),
            ],
            secretsDir: '/run/secrets/feed',
            wirePrefix: 'FlexCrm',
            cells: ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
            controlPlaneCell: 'central',
            wireSignatureSuffix: 'Context-Sig',
            scopeIdClaim: 'company_id',
            scopeModeClaim: 'company_mode',
            gucPrefix: 'flexcrm',
            scopeGucNoun: 'company',
            searchPath: ['feed', 'audit', 'integration', 'ext', 'pg_temp'],
            envPrefix: 'AUDIT_',
            scopeDeniedErrorCode: 'audit_scope_denied',
            assertScopeBound: AuditScope::requireBound(...),
            entitlementSignaturePrefix: 'flexcrm:entitlement_snapshot:v1:',
            allowedEntitlementKeys: [
                'comms.webhooks.enabled', 'audit.webhooks.enabled',
                'soc.feed.enabled', 'soc.announcements.requires_ack', 'soc.groups_max', 'soc.post_attachments_max',
                'soc.poll_options_max', 'soc.fanout_batch_size', 'audit.retention_days',
            ],
            uncachedEntitlementKeys: ['comms.webhooks.enabled', 'audit.webhooks.enabled'],
            entitlementSecretsDir: self::resolveSecretDir('FEED_ENTITLEMENT_KEY_DIR', 'COMMS_ENTITLEMENT_KEY_DIR', '/run/secrets/feed/entitlements'),
            wireSecretsDir: self::resolveSecretDir('FEED_WIRE_KEY_DIR', 'COMMS_WIRE_KEY_DIR', '/run/secrets/feed/wire'),
        );
        $app->make('config')->set('packman.schema.auto_load_migrations', false);
        $app->booting(static fn () => config()->set('packman.schema.auto_load_migrations', false));

        $app->when(FeedWorker::class)->needs(ConsumerHandlerInterface::class)->give(FeedEventConsumer::class);
        $app->bind(FeedAnnouncementFanoutJob::class, static fn ($app): FeedAnnouncementFanoutJob => new FeedAnnouncementFanoutJob(
            $app->make(DatabaseManager::class),
            $app->make(TariffGatePort::class),
            $app->make(ConnectionHygiene::class),
            $app->make(WireClient::class),
            static fn (ScopeContext $scope, string $peer) => CellRuntimeBindings::wireIdentity($app, $scope, $peer),
        ));

        OutboundWebhookBindings::register($app);
        ErasureBindings::register($app);
    }

    private static function resolveSecretDir(string $primary, string $fallback, string $default): string
    {
        return self::nonEmptyEnv($primary) ?? self::nonEmptyEnv($fallback) ?? $default;
    }

    private static function nonEmptyEnv(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function boot(QueueRegistry $queue): void
    {
        OutboundWebhookBindings::registerQueue($this->app, $queue);
        $queue->register(FeedAnnouncementFanoutJob::OPERATION, function (array $input): int {
            $scope = CellRuntimeBindings::workerScope($this->app, (string) $input['account_id'], (string) $input['company_id']);

            return $this->app->make(FeedAnnouncementFanoutJob::class)->handle(
                $scope,
                (string) $input['post_id'],
                (string) $input['source_event_id'],
            );
        });
    }
}
