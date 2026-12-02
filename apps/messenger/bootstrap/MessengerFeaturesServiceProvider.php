<?php

declare(strict_types=1);

namespace FlexCrm\Messenger;

use FlexChassis\Runtime\Bootstrap\CellRuntimeBindings;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\Tenancy\ScopeBindingValidator;
use FlexCrm\Modules\Messenger\Infrastructure\OutboundWebhookBindings;
use Illuminate\Support\ServiceProvider;

final class MessengerFeaturesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        CellRuntimeBindings::register(
            $app,
            cell: 'comms',
            peers: ['ai' => (string) getenv('FLEXCRM_AI_WIRE_ORIGIN')],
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
            assertScopeBound: ScopeBindingValidator::forCell(
                'flexcrm',
                'company',
                ['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp'],
            ),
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
        $app->tag([
            \FlexCrm\Modules\Messenger\Infrastructure\Mcp\MessengerMcpToolContributor::class,
            \FlexCrm\Modules\Notifications\Infrastructure\Mcp\NotificationsMcpToolContributor::class,
        ], 'flexcrm.ai.mcp_tool_contributors');
        OutboundWebhookBindings::register($app);
    }

    public function boot(QueueRegistry $queue): void
    {
        OutboundWebhookBindings::registerQueue($this->app, $queue);
    }
}
