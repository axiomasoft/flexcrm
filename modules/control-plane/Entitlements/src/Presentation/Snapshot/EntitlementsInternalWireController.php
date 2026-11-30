<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Presentation\Snapshot;

use Closure;
use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotExportService;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireIdentity;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotStore;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\VerticalSlotChangeService;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Routing\Router;
use JsonException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

final readonly class EntitlementsInternalWireController
{
    private const string PREFIX = '/internal/v1/entitlements/';
    private const array CALLERS = ['crm-core', 'office-files', 'comms-social', 'ai-gateway'];

    public function __construct(
        private WireProtocol $wire,
        private DatabaseManager $connections,
        private CentralDatabase $database,
        private Connection|Closure $nonceStore,
        private SnapshotWireAuthority $authority,
        private SnapshotStore $store,
        private SnapshotExportService $snapshots,
        private VerticalSlotChangeService $slots,
        private JcsCanonicalizer $jcs,
        private LoggerInterface $log,
        private string $spaceId,
    ) {}

    public static function routes(Router $router): void
    {
        $router->get(self::PREFIX.'{accountId}/snapshot', self::class)->name('cp.entitlements.get_signed_snapshot');
        $router->post(self::PREFIX.'sync-snapshot', self::class)->name('cp.entitlements.sync_snapshot');
        $router->post(self::PREFIX.'assign-vertical-slot', self::class)->name('cp.entitlements.assign_vertical_slot');
    }

    public function __invoke(Request $request): Response
    {
        try {
            foreach ($this->connections->getConnections() as $connection) {
                if ($connection->transactionLevel() !== 0) {
                    throw new WireError('wire_inside_transaction', 503, 'Entitlement Wire requires Tx0.', true);
                }
            }
            $path = $request->getPathInfo();
            $operation = $this->operation($path);
            $body = $request->getContent();
            if (strlen($body) > 4096) {
                throw new WireError('entitlement_request_too_large', 413, 'Entitlement Wire request exceeds its maximum size.');
            }
            $call = $this->wire->verifyRequest(new WireRequest($request->method(), $path, $request->headers->all(), $body), $operation);
        } catch (WireError $error) {
            return $this->http($this->wire->badRequest($error));
        }

        try {
            $this->guard($call);
            $result = $operation->mutation ? $this->mutation($call) : $this->read($call, $request);
            $call->deadline->statementTimeoutMs();
        } catch (WireError $error) {
            $result = $this->wire->failure($error, $call->traceparent);
        } catch (RuntimeException|JsonException|\RedisException|\Predis\Connection\ConnectionException $failure) {
            if ($failure instanceof QueryException && in_array($failure->errorInfo[0] ?? null, ['55P03', '40P01', '40001'], true)) {
                $error = new WireError('command_in_progress', 409, 'An entitlement command is in progress.', true);
            } else {
                $this->log->error('Entitlement Wire operation unavailable', ['operation_id' => $call->operationId, 'exception' => $failure]);
                $error = new WireError('entitlement_snapshot_stale', 503, 'Entitlement service is unavailable.', true);
            }
            $result = $this->wire->failure($error, $call->traceparent);
        }

        return $this->http($this->wire->response($call, $result));
    }

    private function operation(string $path): WireOperation
    {
        return match ($path) {
            self::PREFIX.'sync-snapshot' => new WireOperation('cp.entitlements.sync_snapshot', 'POST', $path, accountLevel: true),
            self::PREFIX.'assign-vertical-slot' => new WireOperation('cp.entitlements.assign_vertical_slot', 'POST', $path, accountLevel: true),
            default => $this->readOperation($path),
        };
    }

    private function readOperation(string $path): WireOperation
    {
        $account = substr($path, strlen(self::PREFIX), -strlen('/snapshot'));
        if ($path !== self::PREFIX.$account.'/snapshot' || preg_match(WireContext::UUID_V7, $account) !== 1) {
            throw new WireError('invalid_route', 404, 'Unknown entitlement Wire route.');
        }

        return new WireOperation('cp.entitlements.get_signed_snapshot', 'GET', $path, mutation: false, accountLevel: true);
    }

    private function guard(WireCall $call): void
    {
        $context = $call->context;
        if (!in_array($context->issuerCell, $call->operation->mutation ? ['crm-core'] : self::CALLERS, true)
            || ($call->operation->mutation && ($call->payload()->account_id ?? null) !== $context->accountId)
            || (!$call->operation->mutation && $call->operation->path !== self::PREFIX.$context->accountId.'/snapshot')) {
            throw new WireError('invalid_tenant_binding', 403, 'Wire context is outside the entitlement operation scope.');
        }
        $this->store->assertActiveBinding($this->database->verified(), $call);
        $redis = $this->nonceStore instanceof Closure ? ($this->nonceStore)() : $this->nonceStore;
        if (!$redis->set('ent:wire:nonce:'.$context->issuerCell.':'.$context->nonce, '1', 'EX', 65, 'NX')) {
            throw new WireError('wire_replay_detected', 409, 'Wire request nonce was already used.');
        }
    }

    private function read(WireCall $call, Request $request): WireResult
    {
        $payload = get_object_vars($call->payload());
        $minimum = $payload['min_epoch'] ?? 1;
        $filter = $request->query('min_epoch');
        if (array_diff(array_keys($payload), ['min_epoch']) !== [] || !is_int($minimum) || $minimum < 1
            || ($filter !== null && (!is_string($filter) || preg_match('/\A[1-9][0-9]{0,15}\z/', $filter) !== 1))
            || max($minimum, (int) $filter) > 9_007_199_254_740_991) {
            throw new WireError('validation_failed', 422, 'Invalid entitlement epoch filter.');
        }
        $grant = $this->grant($call);
        $minimum = max($minimum, (int) $filter, $call->context->policyEpoch);
        $account = $grant->accountId;
        try {
            $snapshot = $this->snapshots->read($this->spaceId, $account);
        } catch (WireError $error) {
            if ($error->errorCode !== 'entitlement_snapshot_stale') {
                throw $error;
            }
            $snapshot = $this->snapshots->export($grant, $call->deadline, function (PostgresConnection $db, Closure $write) use ($call, $account) {
                $this->store->assertActiveBinding($db, $call, lock: true);
                $current = $this->store->latest($db, $this->spaceId, $account);
                if ($current !== null && (new DateTimeImmutable($current->claims()->expires_at))->getTimestamp() >= time()) {
                    return $current;
                }

                return $write();
            });
        }
        if ($snapshot->claims()->policy_epoch < $minimum) {
            throw new WireError('entitlement_snapshot_stale', 503, 'The required entitlement epoch is unavailable.', true);
        }
        $data = json_decode($snapshot->envelope($this->jcs), false, flags: JSON_THROW_ON_ERROR);

        return WireResult::applied($data, revision: $data->policy_epoch);
    }

    private function mutation(WireCall $call): WireResult
    {
        $body = $call->payload();
        $sync = $call->operation->name === 'cp.entitlements.sync_snapshot';
        $this->validateMutation($body, $sync);
        $grant = $this->grant($call);
        $command = SnapshotWireIdentity::fromCall($call);
        $replay = $this->observeReplay($this->database->verified(), $call, $command);
        if ($replay !== null) {
            return $replay;
        }
        $commit = function (PostgresConnection $db, Closure $write) use ($call, $command, $grant, $body, $sync): WireResult {
            $this->store->assertActiveBinding($db, $call, lock: true);
            $replay = $this->observeReplay($db, $call, $command);
            if ($replay !== null) {
                return $replay;
            }
            $this->grant($call);
            // Earlier workers could commit the slot intent before signing the response.
            if (!$sync && $this->store->wireIntent($db, $grant->accountId, $command, materialized: false) === null) {
                $version = $body->action === 'assign' ? $this->authority->purchasedVersion($call, $body->slot) : null;
                if ($body->action === 'assign' && $version === null) {
                    throw new WireError('slot_not_purchased', 402, 'The account has no purchased version for the slot.');
                }
                $effective = isset($body->effective_at) ? new DateTimeImmutable($body->effective_at) : null;
                $this->slots->change($db, $call, $grant, $body->slot, $version, $effective);
            }
            $data = json_decode($write()->envelope($this->jcs), false, flags: JSON_THROW_ON_ERROR);

            return WireResult::applied($data, revision: $data->policy_epoch);
        };

        return $sync
            ? $this->snapshots->export($grant, $call->deadline, $commit, $command)
            : $this->snapshots->mutate($grant, $commit, $call->deadline, $command);
    }

    private function validateMutation(stdClass $body, bool $sync): void
    {
        $fields = array_keys(get_object_vars($body));
        if ($sync) {
            if (count($fields) === 2 && is_string($body->reason ?? null) && trim($body->reason) !== '' && strlen($body->reason) <= 200) {
                return;
            }
        } elseif (array_diff($fields, ['account_id', 'slot', 'action', 'effective_at']) === []
            && in_array($body->slot ?? null, ['app:construction', 'app:tenant_commerce', 'app:attendance'], true)
            && in_array($body->action ?? null, ['assign', 'revoke'], true)) {
            if (!property_exists($body, 'effective_at')) {
                return;
            }
            $value = $body->effective_at;
            $normalized = is_string($value) ? str_replace('Z', '+00:00', $value) : '';
            $date = str_contains($normalized, "\0") ? false : DateTimeImmutable::createFromFormat(DATE_ATOM, $normalized);
            if ($date !== false && $date->format(DATE_ATOM) === $normalized) {
                return;
            }
        }

        throw new WireError('validation_failed', 422, 'Invalid entitlement mutation payload.');
    }

    private function grant(WireCall $call): AuthorityGrant
    {
        $grant = $this->authority->authorize($call);
        if ($grant->spaceId !== $this->spaceId || $grant->accountId !== $call->context->accountId || $grant->expiresAt->getTimestamp() <= time()) {
            throw new WireError('entitlement_unverifiable', 403, 'Entitlement authority does not match the Wire account.');
        }

        return $grant;
    }

    private function observeReplay(PostgresConnection $db, WireCall $call, SnapshotWireIdentity $command): ?WireResult
    {
        $intent = $this->store->wireIntent($db, $call->context->accountId, $command);
        if ($intent === null) {
            return null;
        }
        $data = json_decode($intent->snapshot, false, flags: JSON_THROW_ON_ERROR);

        return WireResult::applied($data, revision: $data->policy_epoch)->asReplay();
    }

    private function http(WireResponse $wire): Response
    {
        return new Response($wire->body, $wire->status, $wire->headers);
    }
}
