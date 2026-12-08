<?php

declare(strict_types=1);

namespace FlexCrm\Messenger;

use Chatom\Messages\Contracts\Messages;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Runtime\Bootstrap\CellRuntimeBindings;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Runtime\Tenancy\ScopeBindingValidator;
use FlexChassis\Wire\Server\PgAccessEpochFence;
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\MessengerSubjectErasureHandler;
use FlexCrm\Modules\Messenger\Presentation\Wire\MessengerErasureWireController;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Contracts\RealtimeBroker;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

final class MessengerFeaturesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        CellRuntimeBindings::register(
            $app,
            cell: 'messenger',
            peers: ['ai' => (string) getenv('FLEXCRM_AI_WIRE_ORIGIN')],
            secretsDir: '/run/secrets/messenger',
            wirePrefix: 'FlexCrm',
            cells: ['central', 'crm', 'files', 'comms', 'messenger', 'feed', 'ai'],
            controlPlaneCell: 'central',
            wireSignatureSuffix: 'Context-Sig',
            scopeIdClaim: 'company_id',
            scopeModeClaim: 'company_mode',
            gucPrefix: 'flexcrm',
            scopeGucNoun: 'company',
            searchPath: ['messenger', 'notifications', 'integration', 'ext', 'pg_temp'],
            envPrefix: 'AUDIT_',
            scopeDeniedErrorCode: 'messenger_scope_denied',
            assertScopeBound: ScopeBindingValidator::forCell(
                'flexcrm',
                'company',
                ['messenger', 'notifications', 'integration', 'ext', 'pg_temp'],
            ),
            entitlementSignaturePrefix: 'flexcrm:entitlement_snapshot:v1:',
            allowedEntitlementKeys: [
                'comms.messenger.enabled', 'comms.voice_messages.enabled', 'audit.webhooks.enabled',
                'soc.feed.enabled', 'soc.announcements.requires_ack', 'soc.groups_max', 'soc.post_attachments_max',
                'soc.poll_options_max', 'soc.fanout_batch_size', 'audit.retention_days',
            ],
            uncachedEntitlementKeys: ['audit.webhooks.enabled'],
            entitlementSecretsDir: self::secretDir('MESSENGER_ENTITLEMENT_KEY_DIR', 'COMMS_ENTITLEMENT_KEY_DIR', '/run/secrets/messenger/entitlements'),
            wireSecretsDir: self::secretDir('MESSENGER_WIRE_KEY_DIR', 'COMMS_WIRE_KEY_DIR', '/run/secrets/messenger/wire'),
        );
        $app->bind(MessengerSubjectErasureHandler::class, static fn ($app): MessengerSubjectErasureHandler => new MessengerSubjectErasureHandler(
            $app->make(DatabaseManager::class)->connection('pgsql'),
            $app->make(Messages::class),
            $app->make(RealtimeBroker::class),
            static fn (string $accountId, string $subjectId, string $jobId): array => $app->make(RealtimeSessions::class)->revoke($accountId, $subjectId, $jobId),
            stateGuard: $app->make(StateMachineSqlGuard::class),
        ));
        $app->bind(MessengerErasureWireController::class, static fn ($app): MessengerErasureWireController => new MessengerErasureWireController(
            $app->make(DatabaseManager::class),
            $app->make(CellProcessScope::class),
            $app->make(PgAccessEpochFence::class),
            $app->make(MessengerSubjectErasureHandler::class),
        ));
    }

    public function boot(QueueRegistry $queue): void
    {
    }

    private static function secretDir(string $primary, string $fallback, string $default): string
    {
        return (string) (getenv($primary) ?: getenv($fallback) ?: $default);
    }
}
