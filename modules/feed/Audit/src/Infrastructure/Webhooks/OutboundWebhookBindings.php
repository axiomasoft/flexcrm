<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Webhooks;

use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Entitlements\TariffGatePort;
use Flex\Kernel\Problem\{DomainProblem, ProblemCategory};
use Flex\Kernel\Scope\ScopeContext;
use Flex\Outbox\Writer\OutboxWriter;
use Flex\Runtime\Bootstrap\CellRuntimeBindings;
use Flex\Runtime\QueueRegistry;
use Flex\Runtime\Wire\MountedWireIdentity;
use Flex\Runtime\{ConnectionHygiene, FileSecrets};
use Flex\Wire\Client\WireClient;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Audit\Application\Webhooks\Actions\DeliverOutboundWebhookJob;
use FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookControl;
use FlexCrm\Modules\Audit\Domain\AuditAccess;
use FlexCrm\Modules\Audit\Infrastructure\Security\PgAuditRoleProofResolver;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories\{PgWebhookControlStore, PgWebhookDeliveryStore, PgWebhookFanoutStore};
use FlexCrm\Modules\Audit\Presentation\Http\AuditPrincipal;
use FlexCrm\Modules\Audit\Presentation\Http\Webhooks\WebhookController;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

final class OutboundWebhookBindings
{
    private const string WEBHOOK_ENTITLEMENT = 'audit.webhooks.enabled';

    public static function register(Application $app): void
    {
        $app->bindIf(AuditPrincipal::class, static fn (Application $app): AuditPrincipal => new AuditPrincipal(
            static function (Request $request) use ($app): ?AuditAccess {
                $token = $request->bearerToken();
                if (!is_string($token) || $token === '' || !$app->bound(PgAuditRoleProofResolver::class)) {
                    return null;
                }
                try {
                    $role = $app->make(PgAuditRoleProofResolver::class)->resolve($token, requiredPermission: null);

                    return new AuditAccess($role->scope, $role->permissions());
                } catch (InvalidArgumentException) {
                    return null;
                }
            },
        ));
        $canonicalize = static fn (string $json): string => (new JcsCanonicalizer())->canonicalize($json, zeroFloat: true);
        $app->bind(WebhookController::class, static function ($app) use ($canonicalize): WebhookController {
            $store = new PgWebhookControlStore($app->make(DatabaseManager::class)->connection('pgsql'), new OutboxWriter(rejectFloats: true));
            $keys = new FileSecrets((string) (getenv('FEED_WEBHOOK_KEY_DIR') ?: getenv('COMMS_WEBHOOK_KEY_DIR') ?: '/run/secrets/feed/webhooks'));

            $admit = static function (Request $request) use ($app): ScopeContext {
                try {
                    $access = $app->make(AuditPrincipal::class)->resolve($request);
                } catch (DomainProblem) {
                    throw new DomainProblem(ProblemCategory::Authorization, 'audit.webhook_management_denied', 'Webhook management denied.');
                }
                if (!in_array('integrations.webhook.manage', $access->capabilities, true)) {
                    throw new DomainProblem(ProblemCategory::Authorization, 'audit.webhook_management_denied', 'Webhook management denied.');
                }
                try {
                    $enabled = $app->make(TariffGatePort::class)->hasFeature($access->scope->accountId, self::WEBHOOK_ENTITLEMENT);
                } catch (Throwable) {
                    throw new DomainProblem(ProblemCategory::Unavailable, 'audit.tariff_entitlements_unavailable', 'Tariff entitlements unavailable.');
                }
                if (!$enabled) {
                    throw new DomainProblem(ProblemCategory::Authorization, 'audit.tariff_feature_disabled', 'Webhook feature is disabled.');
                }

                return $access->scope;
            };

            return new WebhookController($store, new WebhookControl($store, new AesWebhookSecretCipher($keys), $canonicalize), $admit);
        });
        $app->bind(PgWebhookDeliveryStore::class, static fn ($app) => new PgWebhookDeliveryStore(
            $app->make(DatabaseManager::class)->connection('pgsql'), new OutboxWriter(rejectFloats: true),
        ));
        $app->bind(OutboundWebhookOutboxConsumer::class, static fn ($app) => new OutboundWebhookOutboxConsumer(
            new PgWebhookFanoutStore($app->make(DatabaseManager::class)->connection('pgsql'), new OutboundWebhookProjection(),
                $app->make(TariffGatePort::class)),
            $app->make(QueueRegistry::class),
            $app->make(ConnectionHygiene::class),
            static fn (EventEnvelope $event): ScopeContext => CellRuntimeBindings::workerScope($app, $event->accountId, $event->scopeId),
        ));
    }

    public static function registerQueue(Application $app, QueueRegistry $queue): void
    {
        $queue->register(OutboundWebhookOutboxConsumer::JOB, static function (array $input) use ($app): string {
            $scope = CellRuntimeBindings::workerScope($app, $input['account_id'], $input['company_id']);
            if (!Uuid::isValid($input['delivery_id'])) {
                throw new RuntimeException('Invalid queued webhook delivery.');
            }
            $db = $app->make(DatabaseManager::class)->connection('pgsql');
            if (!in_array($db->getConfig('username'), ['feed_worker', 'feed_worker'], true)) {
                throw new RuntimeException('Webhook delivery requires the Feed worker role.');
            }
            $keys = new FileSecrets((string) (getenv('FEED_WEBHOOK_KEY_DIR') ?: getenv('COMMS_WEBHOOK_KEY_DIR') ?: '/run/secrets/feed/webhooks'));
            $job = new DeliverOutboundWebhookJob($app->make(PgWebhookDeliveryStore::class),
                new WireProxymaWebhookDelivery(
                    $app->make(WireClient::class),
                    $app->make(MountedWireIdentity::class)->forScope($scope, 'ai'),
                ),
                new AesWebhookSecretCipher($keys), $app->make(TariffGatePort::class));
            $job->handle($scope, $input['delivery_id']);

            return $input['delivery_id'];
        });
    }
}
