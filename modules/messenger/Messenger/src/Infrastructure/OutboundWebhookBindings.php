<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure;

use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexChassis\Runtime\Bootstrap\CellRuntimeBindings;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\{ConnectionHygiene, FileSecrets};
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Audit\Application\Webhooks\Actions\DeliverOutboundWebhookJob;
use FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookControl;
use FlexCrm\Modules\Audit\Application\Webhooks\WebhookProblem;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\AesWebhookSecretCipher;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories\PgWebhookControlStore;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories\{PgWebhookDeliveryStore, PgWebhookFanoutStore};
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\{OutboundWebhookOutboxConsumer, OutboundWebhookProjection, WireProxymaWebhookDelivery};
use FlexCrm\Modules\Audit\Presentation\Http\Webhooks\WebhookController;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use FlexCrm\Modules\Messenger\Domain\{MessengerAccess, MessengerProblem};
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class OutboundWebhookBindings
{
    public static function register(Application $app): void
    {
        $canonicalize = static fn (string $json): string => (new JcsCanonicalizer())->canonicalize($json, zeroFloat: true);
        $app->bind(WebhookController::class, static function ($app) use ($canonicalize): WebhookController {
            $store = new PgWebhookControlStore($app->make(DatabaseManager::class)->connection('pgsql'), new OutboxWriter(rejectFloats: true));
            $keys = new FileSecrets((string) (getenv('COMMS_WEBHOOK_KEY_DIR') ?: '/run/secrets/comms/webhooks'));

            $admit = static function (Request $request) use ($app): ScopeContext {
                $access = $request->attributes->get(MessengerAccess::class);
                if (!$access instanceof MessengerAccess || !in_array('integrations.webhook.manage', $access->capabilities, true)) {
                    throw new WebhookProblem(403, 'webhook_management_denied');
                }
                try {
                    $app->make(ValidateTariffEntitlementStage::class)
                        ->requireFeature($access->scope->accountId, ValidateTariffEntitlementStage::WEBHOOKS);
                } catch (MessengerProblem $error) {
                    throw new WebhookProblem($error->status, $error->problemCode);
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
            if ($db->getConfig('username') !== 'comms_social_worker') {
                throw new RuntimeException('Webhook delivery requires the Comms worker role.');
            }
            $keys = new FileSecrets((string) (getenv('COMMS_WEBHOOK_KEY_DIR') ?: '/run/secrets/comms/webhooks'));
            $job = new DeliverOutboundWebhookJob($app->make(PgWebhookDeliveryStore::class),
                new WireProxymaWebhookDelivery($app->make(WireClient::class), CellRuntimeBindings::wireIdentity($app, $scope, 'ai')),
                new AesWebhookSecretCipher($keys), $app->make(TariffGatePort::class));
            $job->handle($scope, $input['delivery_id']);

            return $input['delivery_id'];
        });
    }
}
