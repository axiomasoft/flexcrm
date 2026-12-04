<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\ExternalEgress\Contracts\WebhookEgress;
use FlexCrm\Modules\ExternalEgress\Domain\WebhookDestinationPolicy;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Contracts\Authorization\Authorizer;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Contracts\Execution\OutboundClient;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Execution\{AttemptResult, AuthorizedWireRequest, BlockedReason, Duration, ExecutionBlocked, ExecutionContext, ExecutionDeferred, ExecutionSucceeded, IdempotencyClass, OperationCorrelation, OutboundRequest, OwnerRef, PreparedHeaders, RequestTimeoutPolicy, SafeUrl, Uuid, WireBody};
use Proxyma\Domain\Policy\{SubjectChain, SubjectRef, TenantContext, TenantKey};
use Proxyma\Infrastructure\Http\PhysicalHttpTransport;
use RuntimeException;
use Throwable;

final readonly class WebhookProxymaTransport implements WebhookEgress
{
    public function __construct(private Application $app, private DatabaseManager $connections,
        private WebhookDestinationPolicy $policy) {}

    public function deliver(string $subscription, string $url, string $body, array $headers): array
    {
        $call = self::currentCall($this->app);
        $request = $this->app->make('request');
        $this->policy->host($url);
        $safe = new SafeUrl($url);
        $tenant = new TenantKey($call->context->accountId.':'.$call->context->scopeId);
        $key = $call->idempotencyKey ?? throw new InvalidArgumentException('A webhook idempotency key is required.');
        $delivery = $headers['FlexCrm-Delivery-Id'];
        $db = $this->connections->connection('tenant_ai_pxm');
        $receipts = new WebhookDeliveryRepository($db);
        $known = $receipts->existing($tenant->value, $delivery, $key, $call->inputHash->value);
        if ($known !== null) {
            return $known;
        }

        $timestamp = (int) $headers['FlexCrm-Webhook-Timestamp'];
        if (abs(time() - $timestamp) >= 300) {
            throw new WireError('webhook_timestamp_expired', 422, 'The webhook signature timestamp has expired.');
        }
        $targetId = $db->table('ai_pxm.pxm_targets')->useWritePdo()->where('tenant_key', $tenant->value)
            ->where('canonical_origin', $safe->origin->value())->whereNull('retired_at')->orderBy('id')->value('id');
        if (!is_string($targetId)) {
            throw new WireError('destination_forbidden', 422, 'The destination has no approved Proxyma target.');
        }
        $secretDirectory = (string) config('proxyma.policy.project_defaults.receipt_key_directory');
        $secret = (new FileSecrets($secretDirectory))->key('webhook-receipts.json', 32)['key'];
        $budget = $call->deadline->statementTimeoutMs();
        $timeout = min(15000, $budget - 500);
        if ($timeout < 1) {
            throw \FlexChassis\Wire\Client\WireDeadlineBudget::exceeded();
        }
        $fingerprint = hash('sha256', json_encode([$subscription, $url, hash('sha256', $body)], JSON_THROW_ON_ERROR));
        $claim = $receipts->claim($tenant->value, $delivery, $key, $call, $subscription, $fingerprint);
        if ($claim !== null) {
            return $claim;
        }
        $attempt = new Uuid($call->operationId);
        $owner = new OwnerRef($tenant, 'webhook_delivery', $attempt->value, $call->inputHash->value);
        $deadline = (new DateTimeImmutable())->modify('+'.$budget.' milliseconds');
        $context = new ExecutionContext(new OperationCorrelation($attempt, $owner, $deadline, $key),
            new SubjectChain(new SubjectRef($tenant, 'webhook_subscription', $subscription)),
            new Duration($budget), (int) hrtime(true) + $budget * 1_000_000);
        $outbound = new OutboundRequest($attempt, new Uuid($targetId), 'POST', $safe,
            new RequestTimeoutPolicy(min($timeout, 2000), $timeout, $timeout, cleanupMarginMs: 50),
            IdempotencyClass::AmbiguousWrite, new PreparedHeaders($headers), WireBody::fromString($body),
            trafficKey: 'edo_and_webhooks', sendLimit: 1);

        $result = $this->app->make(OutboundClient::class)->execute($outbound, $context);
        $address = $request->attributes->get('proxyma.webhook.pinned_ip');
        if ($result instanceof ExecutionBlocked && $result->reason === BlockedReason::UrlPolicyDenied) {
            if ($address === null) {
                $receipts->revoke($tenant->value, $key, true);
            } else {
                $receipts->complete($tenant->value, $key, ['redirect_denied' => true]);
            }
            throw new WireError('destination_forbidden', 422, 'Webhook destination or redirect is forbidden.');
        }
        if ($result instanceof ExecutionDeferred && $result->attemptIds === []) {
            $receipts->revoke($tenant->value, $key, true);
            throw new WireError('webhook_deferred', 429, 'Proxyma deferred the delivery.', true,
                min(86400, max(1, $result->retryAt->value->getTimestamp() - time())));
        }
        $response = match (true) {
            $result instanceof ExecutionSucceeded => $result->response,
            $result instanceof ExecutionDeferred => $result->lastDeliveredResponse,
            default => null,
        };
        if ($response === null || !is_string($address)) {
            if ($result instanceof ExecutionBlocked && $result->attemptIds === [] && $address === null) {
                $receipts->revoke($tenant->value, $key, true);
                throw new WireError('webhook_admission_denied', 403, 'Proxyma denied the delivery.');
            }
            throw new WireError('webhook_delivery_unknown', 503, 'Proxyma could not confirm the physical outcome.', true);
        }
        if ($response->statusCode >= 300 && $response->statusCode < 400) {
            $receipts->complete($tenant->value, $key, ['redirect_denied' => true]);
            throw new WireError('destination_forbidden', 422, 'Webhook redirects are forbidden.');
        }
        $receipt = ['delivery_id' => $delivery, 'attempt_id' => $result->attemptIds[array_key_last($result->attemptIds)]->value,
            'http_status' => $response->statusCode, 'pinned_ip' => $address];
        $retryAfter = $response->header('retry-after');
        if ($response->statusCode === 429 || $retryAfter !== null) {
            $receipt['retry_after_seconds'] = min(86400, max(1,
                is_string($retryAfter) && ctype_digit($retryAfter) ? (int) $retryAfter : 60));
        }
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode($receipt, JSON_THROW_ON_ERROR), true);
        $receipt['receipt_sha256'] = hash_hmac('sha256', $canonical, $secret);
        $receipts->complete($tenant->value, $key, $receipt);
        return $receipt + ['replayed' => false];
    }

    public static function connection(Application $app, array $config, string $name): PostgresConnection
    {
        return new class(static fn () => (new PostgresConnector())->connect($config),
            $config['database'], '', $config + ['name' => $name], $app) extends PostgresConnection
        {
            public function __construct(Closure $pdo, string $database, string $prefix, array $config, private readonly Application $app)
            {
                parent::__construct($pdo, $database, $prefix, $config);
            }

            public function beginTransaction()
            {
                parent::beginTransaction();
                if ($this->transactionLevel() !== 1 || $this->getConfig('username') === 'ai_gateway_migrator') {
                    return;
                }

                try {
                    $call = WebhookProxymaTransport::currentCall($this->app);
                    $principal = $call->context;
                    $dbName = $this->getDatabaseName();
                    $role = $this->getConfig('username');
                    $testDatabase = preg_match('/\Aacc_[0-9a-f]{16}_sim_([0-9a-f]{8})\z/', $dbName, $match) === 1
                        && $match[1] === getenv('FLEXCRM_TEST_RUN_ID') && $this->app->environment('testing');
                    if (!in_array($role, ['ai_gateway_runtime', 'ai_gateway_worker'], true)
                        || (!$testDatabase && preg_match('/\Aacc_[0-9a-f]+\z/', $dbName) !== 1)) {
                        throw new RuntimeException('An explicit AI tenant database and runtime role are required.');
                    }
                    $pdo = $this->getPdo();
                    PostgresIdentity::verify($pdo, $dbName, $role, restricted: true);
                    if ($pdo->query("SELECT current_setting('server_version_num')::int / 10000")->fetchColumn() !== 19) {
                        throw new RuntimeException('Proxyma requires PostgreSQL 19.');
                    }
                    $prefix = 'proxyma.policy.project_defaults.';
                    $scope = new ScopeContext('flexcrm', $principal->accountId, $principal->incarnation, $principal->scopeId,
                        $principal->scopeMode, [$principal->scopeId], $principal->actorId, $principal->activeRoleId,
                        SchemaSearchPath::from(['ai_pxm', 'ext', 'pg_temp']), activeRoleSlug: $principal->activeRoleSlug,
                        scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                            (string) config($prefix.'tenant_resource_ref'), $principal->incarnation, (string) config($prefix.'tenant_recovery_generation'),
                        ), statementTimeoutMs: $call->deadline->statementTimeoutMs());
                    ['sql' => $sql, 'bindings' => $bindings] = TenantSqlTransaction::buildContextCte($scope);
                    $statement = $pdo->prepare($sql);
                    $statement->execute($bindings);
                    if ($statement->fetchColumn() !== true) {
                        throw new RuntimeException('Proxyma tenant binding failed verification.');
                    }
                } catch (Throwable $error) {
                    $this->rollBack();
                    throw $error;
                }
            }

            protected function run($query, $bindings, Closure $callback)
            {
                if ($this->transactionLevel() > 0 || $this->getConfig('username') === 'ai_gateway_migrator' || $this->pretending()) {
                    return parent::run($query, $bindings, $callback);
                }
                return $this->transaction(fn () => parent::run($query, $bindings, $callback));
            }
        };
    }

    public static function currentCall(Application $app): WireCall
    {
        $call = $app->make('request')->attributes->get(WireCall::class);
        if (!$call instanceof WireCall || $call->operation->name !== WebhookProxymaWireEndpoint::OPERATION
            || $call->context->issuerCell !== WebhookProxymaWireEndpoint::ISSUER || $call->context->scopeId === null
            || $call->context->scopeMode !== ScopeMode::Scoped) {
            throw new AuthorizationDenied();
        }
        return $call;
    }

    public static function authorization(Application $app): Authorizer&TenantContextResolver
    {
        return new readonly class($app) implements Authorizer, TenantContextResolver {
            public function __construct(private Application $app) {}

            public function resolve(): TenantContext
            {
                $context = WebhookProxymaTransport::currentCall($this->app)->context;
                return new TenantContext(new TenantKey($context->accountId.':'.$context->scopeId), new ActorRef('service', $context->issuerCell));
            }

            public function authorize(ActorRef $actor, TenantKey $tenant, string $ability, Uuid $resourceId): void
            {
                $context = $this->resolve();
                if (!$context->tenant->equals($tenant) || $actor->type !== 'service' || $actor->id !== $context->actor->id
                    || !in_array($ability, [
                        'catalog.target.read', 'catalog.profile.read', 'catalog.profile.select', 'catalog.route.read',
                        'catalog.route.select', 'policy.resolve', 'execution.operation.create', 'execution.reservation.create',
                        'execution.reservation.cancel',
                    ], true)) {
                    throw new AuthorizationDenied();
                }
            }
        };
    }

    public static function physical(Application $app): PhysicalTransport
    {
        return new readonly class($app->make(PhysicalHttpTransport::class), $app->make(WebhookDestinationPolicy::class),
            $app, $app->make(DatabaseManager::class)) implements PhysicalTransport {
            public function __construct(private PhysicalTransport $http, private WebhookDestinationPolicy $policy,
                private Application $app, private DatabaseManager $connections) {}

            public function sendOnce(AuthorizedWireRequest $request): AttemptResult
            {
                foreach ($this->connections->getConnections() as $db) {
                    if ($db->transactionLevel() !== 0 || $db->getRawPdo() instanceof \PDO && $db->getRawPdo()->inTransaction()) {
                        throw new RuntimeException('Webhook network I/O requires Tx0.');
                    }
                }
                $destination = $request->snapshot->verifiedDestination;
                $this->policy->host($destination->url->reveal());
                foreach ($destination->addresses as $address) {
                    $this->policy->assertPublic($address);
                }
                if ($request->prepared === null || $request->prepared->proxy !== null) {
                    throw new InvalidArgumentException('Webhook egress requires direct, locally pinned TLS.');
                }
                $address = $request->prepared->destination->address;
                $this->policy->assertPublic($address);
                $this->app->make('request')->attributes->set('proxyma.webhook.pinned_ip', $address);
                return $this->http->sendOnce($request);
            }
        };
    }
}
