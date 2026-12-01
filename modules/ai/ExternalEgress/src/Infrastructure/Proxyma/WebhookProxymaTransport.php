<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\ExternalEgress\Application\DeliverWebhookHandler;
use FlexCrm\Modules\ExternalEgress\Contracts\WebhookEgressPort;
use FlexCrm\Modules\ExternalEgress\Domain\WebhookDestinationPolicy;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Request;
use Illuminate\Redis\RedisManager;
use Symfony\Component\HttpFoundation\Response;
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

final readonly class WebhookProxymaTransport implements WebhookEgressPort
{
    public function __construct(private Application $app, private DatabaseManager $connections,
        private Request $request, private WebhookDestinationPolicy $policy) {}

    public function deliver(string $subscription, string $url, string $body, array $headers): array
    {
        $call = self::currentCall($this->app);
        $this->policy->host($url);
        $safe = new SafeUrl($url);
        $tenant = new TenantKey($call->context->accountId.':'.$call->context->companyId);
        $key = $call->idempotencyKey ?? throw new InvalidArgumentException('A webhook idempotency key is required.');
        $delivery = $headers['X-FlexCrm-Delivery-Id'];
        $db = $this->connections->connection('tenant_ai_pxm');
        $receipts = new WebhookDeliveryRepository($db);
        $known = $receipts->existing($tenant->value, $delivery, $key, $call->inputHash->value);
        if ($known !== null) {
            return $known;
        }

        $timestamp = (int) $headers['X-FlexCrm-Webhook-Timestamp'];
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
        $address = $this->request->attributes->get('proxyma.webhook.pinned_ip');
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

    public static function wireEndpoint(Application $app): WebhookProxymaWireEndpoint
    {
        return new WebhookProxymaWireEndpoint($app->make(WireProtocol::class), $app->make(DeliverWebhookHandler::class),
            $app->make(DatabaseManager::class), $app->make(RedisManager::class));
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
                    if (!in_array($role, ['ai_gateway_runtime', 'ai_gateway_worker'], true) || !preg_match('/\Aacc_[0-9a-f]+\z/', $dbName)) {
                        throw new RuntimeException('An explicit AI tenant database and runtime role are required.');
                    }
                    $pdo = $this->getPdo();
                    PostgresIdentity::verify($pdo, $dbName, $role, restricted: true);
                    if ($pdo->query("SELECT current_setting('server_version_num')::int / 10000")->fetchColumn() !== 19) {
                        throw new RuntimeException('Proxyma requires PostgreSQL 19.');
                    }
                    $prefix = 'proxyma.policy.project_defaults.';
                    $scope = new ScopeContext('flexcrm', $principal->accountId, $principal->incarnation, $principal->companyId,
                        $principal->companyMode, [$principal->companyId], $principal->actorId, $principal->activeRoleId,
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
        if (!$call instanceof WireCall || $call->operation->name !== 'ai.proxyma.deliver_webhook'
            || $call->context->issuerCell !== 'comms' || $call->context->companyId === null
            || $call->context->companyMode->isSystem()) {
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
                return new TenantContext(new TenantKey($context->accountId.':'.$context->companyId), new ActorRef('service', 'comms'));
            }

            public function authorize(ActorRef $actor, TenantKey $tenant, string $ability, Uuid $resourceId): void
            {
                $context = $this->resolve();
                if (!$context->tenant->equals($tenant) || $actor->type !== 'service' || $actor->id !== 'comms'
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
            $app->make('request'), $app->make(DatabaseManager::class)) implements PhysicalTransport {
            public function __construct(private PhysicalHttpTransport $http, private WebhookDestinationPolicy $policy,
                private Request $request, private DatabaseManager $connections) {}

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
                $this->request->attributes->set('proxyma.webhook.pinned_ip', $request->prepared->destination->address);
                return $this->http->sendOnce($request);
            }
        };
    }
}

final readonly class WebhookDeliveryRepository
{
    private const TABLE = 'ai_pxm.webhook_delivery_receipts';

    public function __construct(private PostgresConnection $db) {}

    /** @return array<string, mixed>|null */
    public function existing(string $tenant, string $delivery, string $key, string $digest): ?array
    {
        $row = $this->db->table(self::TABLE)->useWritePdo()->where('tenant_key', $tenant)->where('idempotency_key', $key)->first();
        if ($row === null) {
            return null;
        }
        if ($row->delivery_id !== $delivery || !hash_equals($row->request_digest, $digest)) {
            throw new WireError('idempotency_conflict', 409, 'The webhook key already binds another request.');
        }
        if ($row->receipt === null) {
            throw new WireError('webhook_delivery_unknown', 503, 'The existing attempt has an unconfirmed outcome.', true);
        }
        $receipt = json_decode($row->receipt, true, flags: JSON_THROW_ON_ERROR);
        if (($receipt['redirect_denied'] ?? false) === true) {
            throw new WireError('destination_forbidden', 422, 'Webhook redirects are forbidden.');
        }
        return ['replayed' => true] + $receipt;
    }

    /** @return array<string, mixed>|null */
    public function claim(string $tenant, string $delivery, string $key, WireCall $call, string $subscription, string $fingerprint): ?array
    {
        return $this->db->transaction(function () use ($tenant, $delivery, $key, $call, $subscription, $fingerprint): ?array {
            if ($this->db->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))',
                ['proxyma:webhook:'.$tenant.':'.$delivery], false) !== true) {
                throw new WireError('command_in_progress', 409, 'The webhook is already being claimed.', true, 1);
            }
            $known = $this->existing($tenant, $delivery, $key, $call->inputHash->value);
            if ($known !== null) {
                return $known;
            }
            $last = $this->db->table(self::TABLE)->useWritePdo()->where('tenant_key', $tenant)->where('delivery_id', $delivery)
                ->orderByDesc('created_at')->orderByDesc('idempotency_key')->first();
            if ($last !== null) {
                if (!hash_equals($last->delivery_digest, $fingerprint)) {
                    throw new WireError('delivery_conflict', 409, 'The delivery ID already binds another payload.');
                }
                if ($last->receipt === null) {
                    throw new WireError('webhook_delivery_unknown', 503, 'The preceding attempt has an unconfirmed outcome.', true);
                }
                $receipt = json_decode($last->receipt, true, flags: JSON_THROW_ON_ERROR);
                if (($receipt['redirect_denied'] ?? false) === true) {
                    throw new WireError('destination_forbidden', 422, 'Webhook redirects are forbidden.');
                }
                if ($receipt['http_status'] !== 429 && $receipt['http_status'] < 500) {
                    return ['replayed' => true] + $receipt;
                }
            }

            $this->db->table(self::TABLE)->insert([
                'tenant_key' => $tenant, 'delivery_id' => $delivery, 'idempotency_key' => $key,
                'request_digest' => $call->inputHash->value, 'delivery_digest' => $fingerprint,
            ]);
            $scope = 'webhook-subscription:'.$subscription;
            $this->db->table('ai_pxm.pxm_budgets')->insertOrIgnore([
                'tenant_key' => $tenant, 'scope_key' => $scope, 'emission_interval_us' => 1_000_000,
                'burst' => 1, 'max_inflight' => 1, 'mandatory' => true,
            ]);
            $reserved = $this->db->affectingStatement(<<<'SQL'
                UPDATE ai_pxm.pxm_budgets
                SET tat = GREATEST(tat, statement_timestamp()) + emission_interval_us * interval '1 microsecond',
                    send_tat = GREATEST(send_tat, statement_timestamp()) + emission_interval_us * interval '1 microsecond'
                WHERE tenant_key = ? AND scope_key = ?
                  AND GREATEST(tat, send_tat) <= statement_timestamp()
                  AND (cooldown_until IS NULL OR cooldown_until <= statement_timestamp())
                SQL, [$tenant, $scope]);
            if ($reserved !== 1) {
                throw new WireError('webhook_rate_limited', 429, 'The subscription rate limit is active.', true, 1);
            }
            return null;
        });
    }

    public function revoke(string $tenant, string $key, bool $beforeSend): void
    {
        if ($beforeSend) {
            $this->db->table(self::TABLE)->where('tenant_key', $tenant)->where('idempotency_key', $key)
                ->whereNull('receipt')->delete();
        }
    }

    /** @param array<string, mixed> $receipt */
    public function complete(string $tenant, string $key, array $receipt): void
    {
        if ($this->db->table(self::TABLE)->where('tenant_key', $tenant)->where('idempotency_key', $key)
            ->whereNull('receipt')->update(['receipt' => json_encode($receipt, JSON_THROW_ON_ERROR)]) !== 1) {
            throw new RuntimeException('The durable webhook receipt could not be recorded.');
        }
    }
}

final readonly class WebhookProxymaWireEndpoint
{
    public const PATH = '/internal/v1/proxyma/deliver-webhook';
    public const OPERATION = 'ai.proxyma.deliver_webhook';

    public function __construct(private WireProtocol $wire, private DeliverWebhookHandler $deliver,
        private DatabaseManager $connections, private RedisManager $redis) {}

    public function __invoke(Request $request): Response
    {
        try {
            foreach ($this->connections->getConnections() as $connection) {
                if ($connection->transactionLevel() !== 0 || $connection->getRawPdo() instanceof \PDO
                    && $connection->getRawPdo()->inTransaction()) {
                    throw new WireError('wire_inside_transaction', 503, 'Webhook delivery requires Tx0.', true);
                }
            }
            if (strlen($request->getContent()) > 360_448) {
                throw new WireError('payload_too_large', 413, 'Webhook request exceeds its size limit.');
            }
            $call = $this->wire->verifyRequest(
                new WireRequest($request->method(), $request->getPathInfo(), $request->headers->all(), $request->getContent()),
                new WireOperation(self::OPERATION, 'POST', self::PATH),
            );
        } catch (WireError $error) {
            $response = $this->wire->badRequest($error);
            return new Response($response->body, $response->status, $response->headers);
        }

        try {
            if ($call->context->issuerCell !== 'comms' || $call->context->companyMode->isSystem()
                || $call->context->companyId === null || (string) config('proxyma.policy.project_defaults.tenant_account_id') !== $call->context->accountId
                || (string) config('proxyma.policy.project_defaults.tenant_incarnation') !== $call->context->incarnation) {
                throw new WireError('forbidden_issuer', 403, 'Webhook delivery requires the Comms identity and the deployed tenant binding.');
            }
            if (!$this->redis->connection()->set('proxyma:webhook:nonce:'.$call->context->nonce, '1', 'EX', 65, 'NX')) {
                throw new WireError('wire_replay_detected', 409, 'The Wire nonce was already used.');
            }
            $request->attributes->set(WireCall::class, $call);
            $result = $this->deliver->execute($call->payload(), $call->traceparent);
            $wireResult = WireResult::applied((object) $result);
            if ($result['replayed'] === true) {
                $wireResult = $wireResult->asReplay();
            }
        } catch (Throwable $failure) {
            $problem = match (true) {
                $failure instanceof WireError => $failure,
                $failure instanceof InvalidArgumentException => new WireError('destination_forbidden', 422, 'Webhook destination is forbidden.'),
                default => new WireError('webhook_delivery_unknown', 503, 'Webhook delivery could not be confirmed.', true),
            };
            $wireResult = $this->wire->failure($problem, $call->traceparent,
                $problem->status >= 500 ? WireOutcome::Unknown : WireOutcome::NotApplied);
        } finally {
            $request->attributes->remove(WireCall::class);
            $request->attributes->remove('proxyma.webhook.pinned_ip');
        }

        $response = $this->wire->response($call, $wireResult);
        return new Response($response->body, $response->status, $response->headers);
    }
}
