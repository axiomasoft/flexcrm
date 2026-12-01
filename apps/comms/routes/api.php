<?php

declare(strict_types=1);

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
use FlexCrm\Modules\Messenger\Presentation\Http\Erasure\{EraseSubjectWireController, ErasureController, RequireMessengerTariff, RequireOmnichannelWebhookEntitlement};
use Illuminate\Database\{ConnectionInterface, DatabaseManager};
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

$app = app();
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
    new PgErasureJobs($app->make(DatabaseManager::class)->connection('pgsql')), $app, $canonicalize,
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
if ($app->bound(ErasureParticipants::class) && !$app->bound(SubjectErasureOrchestrator::class)) {
    $app->bind(SubjectErasureOrchestrator::class, static function ($app): SubjectErasureOrchestrator {
        $db = $app->make(DatabaseManager::class)->connection('pgsql');
        $audit = new AuditErasureEvidence($app->make(AppendAuditRecordAction::class)->handle(...));
        $secrets = new FileSecrets((string) (getenv('COMMS_ERASURE_KEY_DIR') ?: '/run/secrets/comms/erasure'));

        return new SubjectErasureOrchestrator(new PgErasureJobs($db), $app->make(ErasureParticipants::class),
            new PgFinalizeErasure($db, $audit, $secrets));
    });
}
$router = $app->make(Router::class);

$router->prefix('v1/webhooks')->group(static function (Router $router): void {
    $router->get('subscriptions', [WebhookController::class, 'subscriptions']);
    $router->post('subscriptions', [WebhookController::class, 'create']);
    $router->patch('subscriptions/{id}', [WebhookController::class, 'update'])->whereUuid('id');
    $router->delete('subscriptions/{id}', [WebhookController::class, 'delete'])->whereUuid('id');
    $router->post('subscriptions/{id}/rotate-secret', [WebhookController::class, 'rotate'])->whereUuid('id');
    $router->post('subscriptions/{id}/test', [WebhookController::class, 'test'])->whereUuid('id');
    $router->get('deliveries', [WebhookController::class, 'deliveries']);
    $router->get('deliveries/{id}', [WebhookController::class, 'delivery'])->whereUuid('id');
    $router->post('deliveries/{id}/replay', [WebhookController::class, 'replay'])->whereUuid('id');
});
$router->prefix('v1/erasure')->group(static function (Router $router): void {
    $router->post('requests', [ErasureController::class, 'submit']);
    $router->get('requests/{id}', [ErasureController::class, 'job'])->whereUuid('id');
    $router->get('receipts/{id}', [ErasureController::class, 'receipt'])->whereUuid('id');
});

// Wire stays outside Laravel's automatic /api prefix.
$action = EraseSubjectWireController::class.'@__invoke';
$router->getRoutes()->add((new Route(['POST'], ltrim(EraseSubjectWireController::PATH, '/'),
    ['uses' => $action, 'controller' => $action, 'middleware' => ['api']]))->setRouter($router)->setContainer($app));

foreach ($router->getRoutes()->getRoutes() as $route) {
    if ($route->uri() === 'webhooks/omni/{provider}/{binding_key}' && in_array('POST', $route->methods(), true)) {
        $route->middleware(RequireOmnichannelWebhookEntitlement::class);
    }
    if (str_starts_with($route->uri(), 'api/v1/comms/') && $route->getName() !== null
        && str_starts_with($route->getName(), 'comms.')) {
        $route->middleware(RequireMessengerTariff::class);
    }
}
