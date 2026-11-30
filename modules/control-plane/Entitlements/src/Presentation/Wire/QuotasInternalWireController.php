<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Presentation\Wire;

use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Quotas\CapacityQuotaHandler;
use FlexCrm\Modules\Entitlements\Application\Quotas\SeatOccupancyHandler;
use FlexCrm\Modules\Entitlements\Application\Quotas\StorageGaugeRecorder;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotAuthorityGrants;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotStore;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Redis\RedisManager;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Meters\SeatOccupancy;

final readonly class QuotasInternalWireController
{
    private const array OPERATIONS = [
        '/internal/v1/quotas/acquire-seat' => 'cp.quotas.acquire_seat',
        '/internal/v1/quotas/release-seat' => 'cp.quotas.release_seat',
        '/internal/v1/quotas/acquire-capacity' => 'cp.quotas.acquire_capacity',
        '/internal/v1/quotas/release-capacity' => 'cp.quotas.release_capacity',
        '/internal/v1/entitlements/record-storage-sample' => 'cp.entitlements.record_storage_sample',
    ];

    private const array CAPACITY_ISSUERS = [
        'org.companies.max' => 'crm-core',
        'ai.agents.max' => 'ai-gateway',
        'vert.construction.objects.max' => 'crm-core',
    ];

    public function __construct(
        private WireProtocol $wire,
        private DatabaseManager $connections,
        private CentralDatabase $database,
        private RedisManager $redis,
        private SnapshotStore $bindings,
        private SnapshotAuthorityGrants $grants,
        private AuthorityContext $authority,
        private SeatOccupancyHandler $seats,
        private CapacityQuotaHandler $capacity,
        private StorageGaugeRecorder $storage,
        private LoggerInterface $log,
    ) {}

    public static function routes(Router $router): void
    {
        foreach (self::OPERATIONS as $path => $name) {
            $router->post($path, self::class)->name($name);
        }
    }

    public function __invoke(Request $request): Response
    {
        try {
            foreach ($this->connections->getConnections() as $connection) {
                if ($connection->transactionLevel() !== 0) {
                    throw new WireError('wire_inside_transaction', 503, 'Quota Wire requires Tx0.', true);
                }
            }
            $path = $request->getPathInfo();
            $operation = new WireOperation(
                self::OPERATIONS[$path] ?? throw new WireError('invalid_route', 404, 'Unknown quota operation.'),
                'POST', $path, accountLevel: true,
            );
            $body = $request->getContent();
            if (strlen($body) > 4096) {
                throw new WireError('payload_too_large', 413, 'Quota request exceeds its maximum size.');
            }
            $call = $this->wire->verifyRequest(new WireRequest($request->method(), $path, $request->headers->all(), $body), $operation);
        } catch (WireError $error) {
            return self::http($this->wire->badRequest($error));
        }

        try {
            $call->deadline->statementTimeoutMs();
            $db = $this->database->verified();
            $this->assertQuotaDatabase($db);
            $this->bindings->assertActiveBinding($db, $call);
            $nonce = 'ent:quota:nonce:'.$call->context->issuerCell.':'.$call->context->nonce;
            if (!$this->redis->connection('central')->set($nonce, '1', 'EX', 65, 'NX')) {
                throw new WireError('wire_replay_detected', 409, 'The Wire nonce was already used.');
            }
            $result = $this->execute($db, $call);
            $call->deadline->statementTimeoutMs();
        } catch (WireError $error) {
            $result = $this->failure($call, $error);
        } catch (InvalidArgumentException) {
            $result = $this->failure($call, self::invalidPayload());
        } catch (CatalogRejection $error) {
            $problem = match ($error->getMessage()) {
                'busy' => new WireError('command_in_progress', 409, 'The quota command is in progress.', true, 1),
                'gauge_sample_conflict', 'source_position_conflict' => new WireError('sample_conflict', 409, 'The sample position already has another observation.'),
                default => new WireError('control_plane_unavailable', 503, 'The quota command could not be confirmed.', true),
            };
            $result = $this->failure($call, $problem);
        } catch (RuntimeException|\RedisException|\Predis\Connection\ConnectionException $error) {
            $state = $error instanceof QueryException ? ($error->errorInfo[0] ?? null) : null;
            if ($state === '55P03' || $state === '40001') {
                $problem = new WireError('command_in_progress', 409, 'The quota command is in progress.', true, 1);
            } elseif ($state === '57014') {
                $problem = WireDeadlineBudget::exceeded();
            } else {
                $this->log->error('Quota command unavailable', ['operation_id' => $call->operationId, 'exception' => $error]);
                $problem = new WireError('control_plane_unavailable', 503, 'The quota command could not be confirmed.', true);
            }
            $result = $this->failure($call, $problem);
        }

        return self::http($this->wire->response($call, $result));
    }

    private function assertQuotaDatabase(PostgresConnection $db): void
    {
        if (!in_array($db->getConfig('username'), ['cp_runtime', 'cp_worker'], true) || CentralConnection::database() !== $db) {
            throw new WireError('control_plane_unavailable', 503, 'Quota commands require the verified Control Plane connection.', true);
        }
        $direct = CentralConnection::database(direct: true);
        if ($direct !== $db && ($direct->transactionLevel() !== 0 || $direct->getTablePrefix() !== ''
            || $direct->scalar(<<<'SQL'
                SELECT pg_catalog.current_database() = ? AND session_user = ? AND current_user = session_user
                    AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
                    AND pg_catalog.to_regclass('public.tenant_binding') IS NULL
                    AND pg_catalog.to_regclass('trf_spaces') = pg_catalog.to_regclass('entitlements.trf_spaces')
                SQL, [$db->getDatabaseName(), $db->getConfig('username')], false) !== true)) {
            throw new WireError('control_plane_unavailable', 503, 'The quota storage connection does not match the control database.', true);
        }
    }

    private function execute(PostgresConnection $db, WireCall $call): WireResult
    {
        $account = $call->context->accountId;
        $body = get_object_vars($call->payload());
        if (($body['account_id'] ?? null) !== $account) {
            throw new WireError('invalid_tenant_binding', 403, 'The request account does not match the signed context.');
        }
        $operation = $call->operation->name;
        if ($operation === 'cp.entitlements.record_storage_sample') {
            self::assertIssuer($call, 'office-files');
            $grant = $this->grants->forAccount($db, $account, $call->operationId);
            $replayed = $this->storage->record(new Ref('tariffler', 'space', $grant->spaceId), $call);
            $result = WireResult::applied((object) ['recorded' => true]);

            return $replayed ? $result->asReplay() : $result;
        }
        $metric = $body['metric_key'] ?? null;
        $seat = in_array($operation, ['cp.quotas.acquire_seat', 'cp.quotas.release_seat'], true);
        $release = in_array($operation, ['cp.quotas.release_seat', 'cp.quotas.release_capacity'], true);
        if (!is_string($metric) || ($seat ? $metric !== SeatOccupancyHandler::METRIC : !isset(self::CAPACITY_ISSUERS[$metric]))) {
            throw self::invalidPayload();
        }
        self::assertIssuer($call, $seat ? 'crm-core' : self::CAPACITY_ISSUERS[$metric]);
        $holderField = $seat ? 'seat_holder_id' : 'resource_id';
        $allowed = ['account_id', 'metric_key', $holderField];
        if ($release) {
            if (!$seat || array_key_exists('allocation_ref', $body)) {
                $allowed[] = 'allocation_ref';
            }
        } elseif (!$seat) {
            $allowed[] = $metric === 'org.companies.max' ? 'delta' : 'amount_minor';
        }
        if (count($body) !== count($allowed) || array_diff(array_keys($body), $allowed) !== []) {
            throw self::invalidPayload();
        }
        $holder = self::uuid($body[$holderField] ?? null);
        $allocation = $release && in_array('allocation_ref', $allowed, true) ? self::uuid($body['allocation_ref'] ?? null) : null;
        $amount = $body['amount_minor'] ?? (($body['delta'] ?? null) === 1 ? '1' : null);
        if ($seat && $holder !== $call->context->actorId
            && !in_array($call->context->activeRoleSlug, ['company_owner', 'company_admin'], true)) {
            throw new WireError('entitlement_unverifiable', 403, 'The caller cannot modify this seat.');
        }

        $grant = $this->grants->forAccount($db, $account, $call->operationId);
        $space = new Ref('tariffler', 'space', $grant->spaceId);
        $accountRef = new Ref('flexcrm', 'account', $account);
        $query = new AccessQuery($space, new Ref('flexcrm', $grant->actorType, $grant->actorId), $accountRef, $metric);
        $source = new Ref('flexcrm', $call->context->issuerCell, $account);
        $key = $call->idempotencyKey ?? throw self::invalidPayload();
        $pool = SeatOccupancyHandler::pool($db, $grant->spaceId, $accountRef, $metric, $seat ? PoolMode::Seats : PoolMode::Capacity);
        if ($seat) {
            $holderQuery = SeatOccupancyHandler::holderQuery($query, $holder);
            if ($release && $allocation === null) {
                $allocation = $this->seats->legacyReleaseRef($db, $holderQuery, $pool, $key, $call->operationId);
            }
            $identity = CommandIdentity::fromPayload($space, $source, $release ? SeatOccupancy::RELEASE : SeatOccupancy::ACQUIRE,
                $key, SeatOccupancy::input($holderQuery, $pool, $allocation));
            $command = fn (): CommandReceipt => $this->seats->change($db, $identity, $query, $holderQuery, $pool, $allocation);
        } else {
            $identity = CapacityQuotaHandler::identity($query, $source, $key, $pool, $holder, $allocation, $amount);
            $command = fn (): CommandReceipt => $this->capacity->change($db, $identity, $query, $pool, $holder, $allocation, $amount, $call->deadline);
        }

        $call->deadline->statementTimeoutMs();
        $receipt = $this->authority->withVerifiedGrant(new AuthorityGrant(
            $grant->spaceId, $grant->accountId, $grant->actorType, $grant->actorId, $identity->kind,
            null, $identity->operationKey, $grant->authorityEpoch, $grant->sourceSequence,
            $grant->checkedAt, $grant->expiresAt, $identity->inputDigest,
        ), $command);

        return self::receipt($receipt, $holderField, $holder);
    }

    private static function receipt(CommandReceipt $receipt, string $holderField, string $holder): WireResult
    {
        if ($receipt->resultCode === CommandResultCode::Succeeded && $receipt->resultRef !== null) {
            $result = WireResult::applied((object) [$holderField => $holder, 'allocation_ref' => $receipt->resultRef]);

            return $receipt->replayed ? $result->asReplay() : $result;
        }
        throw match ($receipt->resultCode) {
            CommandResultCode::Busy => new WireError('command_in_progress', 409, 'The quota command is in progress.', true, 1),
            CommandResultCode::IdempotencyConflict => new WireError('idempotency_payload_mismatch', 409, 'The quota command key is already in use.'),
            default => match ($receipt->resultBody['reason'] ?? null) {
                'seat_capacity_exhausted', 'capacity_exhausted' => new WireError('quota_exceeded', 402, 'The occupancy limit is full.'),
                'seat_unavailable', 'capacity_allocation_unavailable' => new WireError('allocation_not_found', 404, 'The allocation is unavailable.'),
                'capacity_already_allocated' => new WireError('capacity_already_allocated', 409, 'The resource already holds capacity.'),
                'authority_unavailable', 'authority_denied' => new WireError('entitlement_unverifiable', 403, 'Quota authority is unavailable.'),
                default => new WireError('control_plane_unavailable', 503, 'The quota command could not be confirmed.', true),
            },
        };
    }

    private static function uuid(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $value) !== 1
            || $value === '00000000-0000-0000-0000-000000000000') {
            throw self::invalidPayload();
        }

        return $value;
    }

    private static function assertIssuer(WireCall $call, string $issuer): void
    {
        if ($call->context->issuerCell !== $issuer) {
            throw new WireError('entitlement_unverifiable', 403, 'The calling cell cannot perform this quota operation.');
        }
    }

    private static function invalidPayload(): WireError
    {
        return new WireError('validation_failed', 422, 'Invalid quota request.');
    }

    private function failure(WireCall $call, WireError $error): WireResult
    {
        return $this->wire->failure($error, $call->traceparent, $error->status >= 500 ? WireOutcome::Unknown : WireOutcome::NotApplied);
    }

    private static function http(WireResponse $wire): Response
    {
        return new Response($wire->body, $wire->status, $wire->headers);
    }
}
