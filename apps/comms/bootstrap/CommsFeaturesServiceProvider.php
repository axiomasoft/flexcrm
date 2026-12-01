<?php

declare(strict_types=1);

namespace FlexCrm\Comms;

use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexChassis\Runtime\{ConnectionHygiene, FileSecrets};
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Server\{AuthzSnapshot, WireCall};
use FlexCrm\Modules\Audit\Application\Actions\AppendAuditRecordAction;
use FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookControl;
use FlexCrm\Modules\Audit\Application\Webhooks\WebhookProblem;
use FlexCrm\Modules\Audit\Infrastructure\Security\{AuditActiveSession, AuditProcessScope, AuditSignedGrant, PgAuditEpochFence};
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\AesWebhookSecretCipher;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories\{PgWebhookControlStore, SignedCommsEntitlements};
use FlexCrm\Modules\Audit\Presentation\Http\Webhooks\WebhookController;
use FlexCrm\Modules\Feed\Infrastructure\Providers\CompanyFeedServiceProvider;
use FlexCrm\Modules\Messenger\Application\Erasure\Ports\ErasureParticipants;
use FlexCrm\Modules\Messenger\Application\Erasure\Services\SubjectErasureOrchestrator;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use FlexCrm\Modules\Messenger\Domain\{MessengerAccess, MessengerProblem};
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\{AuditErasureEvidence, EraseSubjectWireEndpoint, ErasureWireAdmission};
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\Repositories\{PgErasureJobs, PgFinalizeErasure};
use FlexCrm\Modules\Messenger\Presentation\Http\Erasure\{ErasureController};
use Illuminate\Database\{ConnectionInterface, DatabaseManager};
use Illuminate\Http\Request;

use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Client\{CurlWireTransport, WireClient};
use FlexChassis\Wire\Signing\{WireContext, WireHeaderConfig};
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Audit\Application\Webhooks\Actions\DeliverOutboundWebhookJob;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\{OutboundWebhookOutboxConsumer, OutboundWebhookProjection, WireProxymaWebhookDelivery};
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories\{PgWebhookDeliveryStore, PgWebhookFanoutStore};
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\{CommsErasureParticipants, ErasureWorker, KnowKitErasureReceiptConsumer, WireErasureFiles, WireKnowKitSubjectPurge};
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\Repositories\{PgErasureContent, PgErasureInventory};
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Contracts\RealtimePublisherPort;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\ReverbRealtimePublisher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class CommsFeaturesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $app->register(CompanyFeedServiceProvider::class);
        $app->tag([
            \FlexCrm\Modules\Messenger\Infrastructure\Mcp\MessengerMcpToolContributor::class,
            \FlexCrm\Modules\Feed\Infrastructure\Mcp\FeedMcpToolContributor::class,
            \FlexCrm\Modules\Audit\Infrastructure\Mcp\AuditMcpToolContributor::class,
            \FlexCrm\Modules\Notifications\Infrastructure\Mcp\NotificationsMcpToolContributor::class,
        ], 'flexcrm.ai.mcp_tool_contributors');
        if (!$app->bound(TariffGatePort::class)) {
            $app->scoped(TariffGatePort::class, static fn ($app): SignedCommsEntitlements => new SignedCommsEntitlements(
                $app->make('redis'), new FileSecrets((string) (getenv('COMMS_ENTITLEMENT_KEY_DIR') ?: '/run/secrets/comms/entitlements')),
                $app->make(ConnectionHygiene::class), new JcsCanonicalizer(),
            ));
        }
        $canonicalize = static fn (string $json): string => (new JcsCanonicalizer())->canonicalize($json, zeroFloat: true);
        $app->bind(ErasureController::class, static fn ($app): ErasureController => new ErasureController(
            new PgErasureJobs($app->make(DatabaseManager::class)->connection('pgsql')),
            $app->make(SubjectErasureOrchestrator::class), $canonicalize,
        ));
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
        $app->bind(EraseSubjectWireEndpoint::class, static fn ($app): EraseSubjectWireEndpoint => new EraseSubjectWireEndpoint(
            $app->make(DatabaseManager::class),
            static fn (ConnectionInterface $db, string $token): ErasureWireAdmission => new ErasureWireAdmission(
                $db,
                static fn (WireCall $call): ScopeContext => $app->make(AuditProcessScope::class)
                    ->forIdentity($call->context, [$call->context->companyId], $call->deadline->statementTimeoutMs()),
                static function (ConnectionInterface $tx, WireCall $call, AuthzSnapshot $snapshot, array $grant) use ($app): void {
                    $session = AuditActiveSession::from($grant['session_key'] ?? null, $grant['channel'] ?? null);
                    $app->make(PgAuditEpochFence::class)->assertCurrent($tx, $call->context, $session, $snapshot);
                },
                static fn (): array => $app->make(AuditSignedGrant::class)
                    ->verify($token, 'flexcrm-comms-erasure+jwt', 'access-verification.json', 60),
            ),
        ));
        $app->bindIf(ErasureParticipants::class, static fn ($app) => self::erasureParticipants($app));
        if (!$app->bound(SubjectErasureOrchestrator::class)) {
            $app->bind(SubjectErasureOrchestrator::class, static function ($app): SubjectErasureOrchestrator {
                $db = $app->make(DatabaseManager::class)->connection('pgsql');
                $audit = new AuditErasureEvidence($app->make(AppendAuditRecordAction::class)->handle(...));
                $secrets = new FileSecrets((string) (getenv('COMMS_ERASURE_KEY_DIR') ?: '/run/secrets/comms/erasure'));

                return new SubjectErasureOrchestrator(new PgErasureJobs($db), $app->make(ErasureParticipants::class),
                    new PgFinalizeErasure($db, $audit, $secrets));
            });
        }

        $app->bindIf(WireClient::class, static fn ($app) => new WireClient(
            new WireProtocol(self::wireHeaders(), new MountedWireKeys(self::wireSecrets())),
            new CurlWireTransport([
                'ai' => (string) getenv('FLEXCRM_AI_WIRE_ORIGIN'),
                'files' => (string) getenv('FLEXCRM_FILES_WIRE_ORIGIN'),
            ], curl_init(...), curl_exec(...)),
            $app->make(DatabaseManager::class)->getConnections(...),
        ));
        $app->bind(KnowKitErasureReceiptConsumer::class, static fn ($app) => new KnowKitErasureReceiptConsumer(
            new PgErasureJobs($app->make(DatabaseManager::class)->connection('pgsql')),
            static fn (EventEnvelope $event): ScopeContext => self::workerScope($app, $event->accountId, $event->scopeId),
        ));
        $app->bind(ErasureWorker::class, static fn ($app) => new ErasureWorker(
            new PgErasureJobs($app->make(DatabaseManager::class)->connection('pgsql')),
            $app->make(SubjectErasureOrchestrator::class),
            static fn (ScopeContext $scope): string => self::wireIdentity($scope, 'ai')->actorId,
        ));
        $app->bind(PgWebhookDeliveryStore::class, static fn ($app) => new PgWebhookDeliveryStore(
            $app->make(DatabaseManager::class)->connection('pgsql'), new OutboxWriter(rejectFloats: true),
        ));
        $app->bind(OutboundWebhookOutboxConsumer::class, static fn ($app) => new OutboundWebhookOutboxConsumer(
            new PgWebhookFanoutStore($app->make(DatabaseManager::class)->connection('pgsql'), new OutboundWebhookProjection(),
                $app->make(TariffGatePort::class)),
            $app->make(QueueRegistry::class),
            $app->make(ConnectionHygiene::class),
            static fn (EventEnvelope $event): ScopeContext => self::workerScope($app, $event->accountId, $event->scopeId),
        ));
    }

    public function boot(QueueRegistry $queue): void
    {
        $queue->register(OutboundWebhookOutboxConsumer::JOB, function (array $input): string {
            $scope = self::workerScope($this->app, $input['account_id'], $input['company_id']);
            if (!Uuid::isValid($input['delivery_id'])) {
                throw new RuntimeException('Invalid queued webhook delivery.');
            }
            $db = $this->app->make(DatabaseManager::class)->connection('pgsql');
            if ($db->getConfig('username') !== 'comms_social_worker') {
                throw new RuntimeException('Webhook delivery requires the Comms worker role.');
            }
            $keys = new FileSecrets((string) (getenv('COMMS_WEBHOOK_KEY_DIR') ?: '/run/secrets/comms/webhooks'));
            $job = new DeliverOutboundWebhookJob($this->app->make(PgWebhookDeliveryStore::class),
                new WireProxymaWebhookDelivery($this->app->make(WireClient::class), self::wireIdentity($scope, 'ai')),
                new AesWebhookSecretCipher($keys), $this->app->make(TariffGatePort::class));
            $job->handle($scope, $input['delivery_id']);

            return $input['delivery_id'];
        });
    }

    private static function erasureParticipants(Application $app): CommsErasureParticipants
    {
        $db = $app->make(DatabaseManager::class)->connection('pgsql');
        $wire = $app->make(WireClient::class);

        return new CommsErasureParticipants(
            new PgErasureInventory($db),
            new PgErasureContent($db, $app->make(\Chatom\Messages\Contracts\Messages::class)),
            $app->make(RealtimeSessions::class),
            $app->make(RealtimePublisherPort::class),
            new WireErasureFiles($wire),
            new WireKnowKitSubjectPurge($wire),
            new FileSecrets((string) (getenv('COMMS_ERASURE_KEY_DIR') ?: '/run/secrets/comms/erasure')),
            self::wireIdentity(...),
            static function () use ($app): void {
                $app->make(ConnectionHygiene::class)->assertIdle();
                $app->make(ReverbRealtimePublisher::class)->probe();
                $redis = $app->make('redis');
                $redis->connection('reverb_state')->ping();
                $redis->connection('cache')->ping();
                foreach ([
                    'FLEXCRM_FILES_WIRE_ORIGIN' => '/internal/v1/files/nodes/request-erasure',
                    'FLEXCRM_AI_WIRE_ORIGIN' => WireKnowKitSubjectPurge::PATH,
                ] as $setting => $path) {
                    $origin = (string) getenv($setting);
                    if (preg_match('#\Ahttps?://(?:[A-Za-z0-9.-]+|\[[0-9a-fA-F:]+\])(?::[0-9]{1,5})?\z#D', $origin) !== 1) {
                        throw new RuntimeException('An erasure cell origin is unavailable.');
                    }
                    $http = $app->make(Factory::class)->connectTimeout(0.5)->timeout(2)->withoutRedirecting();
                    $ready = $http->get($origin.'/ready');
                    $routes = $http->send('OPTIONS', $origin.$path);
                    if (!$ready->successful() || !$routes->successful()
                        || !in_array('POST', preg_split('/\s*,\s*/', $routes->header('Allow') ?? ''), true)) {
                        throw new RuntimeException('An erasure cell is unavailable.');
                    }
                }
            },
        );
    }

    public static function workerScope(Application $app, string $account, ?string $company): ScopeContext
    {
        if ($company === null || !Uuid::isValid($company)) {
            throw new RuntimeException('A Comms job requires its verified company.');
        }
        $scope = $app->make(AuditProcessScope::class)->resolve($company);
        if ($scope->accountId !== $account) {
            throw new RuntimeException('A Comms job is outside the worker account.');
        }

        return $scope;
    }

    public static function wireIdentity(ScopeContext $scope, string $peer): WireContext
    {
        if ($scope->scopeId === null || !Uuid::isValid($scope->scopeId)) {
            throw new RuntimeException('A scoped company is required to call Wire.');
        }
        $claims = json_decode(self::wireSecrets()->read('worker-'.$scope->scopeId.'.json'), true, flags: JSON_THROW_ON_ERROR);
        $claims['audience_cell'] = $peer;
        $context = WireContext::fromClaims($claims, self::wireHeaders());
        if ($context->accountId !== $scope->accountId || $context->incarnation !== $scope->incarnation
            || $context->companyId !== $scope->scopeId || $context->issuerCell !== 'comms' || $context->companyMode->isSystem()) {
            throw new RuntimeException('Mounted Wire identity is outside the job scope.');
        }

        return $context;
    }

    private static function wireHeaders(): WireHeaderConfig
    {
        return new WireHeaderConfig('FlexCrm', 'comms', signatureSuffix: 'Context-Sig');
    }

    private static function wireSecrets(): FileSecrets
    {
        return new FileSecrets((string) (getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/comms/wire'));
    }
}
