<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Wire;

use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaWireCommand;
use FlexCrm\Modules\Entitlements\Application\Services\QuotaOperationService;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Repositories\SnapshotStore;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Redis\RedisManager;
use InvalidArgumentException;
use JsonException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Database\CentralConnection;

final readonly class QuotasWireEndpoint
{
    public const array OPERATIONS = [
        '/internal/v1/quotas/acquire-seat' => 'cp.quotas.acquire_seat',
        '/internal/v1/quotas/release-seat' => 'cp.quotas.release_seat',
        '/internal/v1/quotas/acquire-capacity' => 'cp.quotas.acquire_capacity',
        '/internal/v1/quotas/release-capacity' => 'cp.quotas.release_capacity',
        '/internal/v1/entitlements/record-storage-sample' => 'cp.entitlements.record_storage_sample',
    ];

    public function __construct(
        private WireProtocol $wire,
        private DatabaseManager $connections,
        private CentralDatabase $database,
        private RedisManager $redis,
        private SnapshotStore $bindings,
        private QuotaOperationService $operations,
        private LoggerInterface $log,
        private ?PresetCapabilityLookup $capabilityLookup = null,
    ) {}

    public function handle(Request $request): Response
    {
        try {
            foreach ($this->connections->getConnections() as $connection) {
                if (TransactionState::isOpen($connection)) {
                    throw new WireError('wire_inside_transaction', 503, 'Quota Wire requires Tx0.', true);
                }
            }
            $path = $request->getPathInfo();
            $operation = new WireOperation(
                self::OPERATIONS[$path] ?? throw new WireError('invalid_route', 404, 'Unknown quota operation.'),
                'POST',
                $path,
                accountLevel: true,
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
            $db = $this->database->verifiedControlPlane();
            $this->assertQuotaDatabase($db);
            $this->bindings->assertActiveBinding($db, $call);
            $nonce = 'ent:quota:nonce:'.$call->context->issuerCell.':'.$call->context->nonce;
            if (!$this->redis->connection('central')->set($nonce, '1', 'EX', 65, 'NX')) {
                throw new WireError('wire_replay_detected', 409, 'The Wire nonce was already used.');
            }
            $payload = get_object_vars($call->payload());
            $lookup = $this->capabilityLookup ?? new PresetCapabilityLookup();
            if (array_key_exists('seat_preset', $payload)) {
                $capabilities = $this->verifiedSeatCapabilities($call, $payload, $lookup);
                unset($payload['seat_preset']);
            } else {
                $capabilities = $lookup->forRoleSlug($call->context->activeRoleSlug);
            }
            $command = new QuotaWireCommand(
                $call->operation->name,
                $call->operationId,
                $call->idempotencyKey,
                $call->inputHash->value,
                $call->context->accountId,
                $call->context->actorId,
                $call->context->activeRoleSlug,
                $call->context->issuerCell,
                $payload,
                $capabilities,
            );
            $outcome = $this->operations->dispatch($command, new WireDeadlineAdapter($call->deadline));
            $call->deadline->statementTimeoutMs();
            $result = WireResult::applied((object) $outcome->data);
            if ($outcome->replayed) {
                $result = $result->asReplay();
            }
        } catch (DomainProblem $problem) {
            $result = $this->failure(
                $call,
                new WireError($problem->legacyV1Code() ?? $problem->errorCode, $problem->httpStatus(), $problem->getMessage(), $problem->isRetryable(), $problem->retryAfterSeconds),
            );
        } catch (WireError $error) {
            $result = $this->failure($call, $error);
        } catch (InvalidArgumentException) {
            $result = $this->failure($call, new WireError('validation_failed', 422, 'Invalid quota request.'));
        } catch (CatalogRejection $error) {
            $problem = match ($error->getMessage()) {
                'busy' => new WireError('command_in_progress', 409, 'The quota command is in progress.', true, 1),
                'gauge_sample_conflict', 'source_position_conflict' => new WireError('sample_conflict', 409, 'The sample position already has another observation.'),
                default => new WireError('control_plane_unavailable', 503, 'The quota command could not be confirmed.', true),
            };
            $result = $this->failure($call, $problem);
        } catch (RuntimeException|JsonException|\RedisException|\Predis\Connection\ConnectionException $error) {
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

        try {
            return self::http($this->wire->response($call, $result));
        } catch (RuntimeException|JsonException $failure) {
            $this->log->error('Quota Wire receipt signing unavailable', ['operation_id' => $call->operationId, 'exception' => $failure]);

            return self::http($this->wire->badRequest(new WireError(
                'control_plane_unavailable', 503, 'Quota receipt signing unavailable.', true,
            )));
        }
    }

    /** @return list<string> */
    private function verifiedSeatCapabilities(WireCall $call, array $payload, PresetCapabilityLookup $lookup): array
    {
        $context = $call->context;
        $preset = match ($context->activeRoleSlug) {
            'company_owner' => 'system.account_owner',
            'company_admin' => 'system.company_admin',
            default => null,
        };
        if ($context->issuerCell !== 'crm' || $context->scopeId === null
            || $context->activeRoleId === null || $context->roleRevision < 1
            || !in_array($call->operation->name, ['cp.quotas.acquire_seat', 'cp.quotas.release_seat'], true)
            || ($payload['metric_key'] ?? null) !== 'org.seats.max'
            || ($payload['account_id'] ?? null) !== $context->accountId
            || $preset === null || $payload['seat_preset'] !== $preset
            || !in_array('org.seats.manage', $lookup->forRoleSlug($preset) ?? [], true)) {
            throw new WireError('entitlement_unverifiable', 403, 'The signed seat authority is invalid.');
        }

        return ['org.seats.manage'];
    }

    private function assertQuotaDatabase(PostgresConnection $db): void
    {
        if (!in_array($db->getConfig('username'), ['cp_runtime', 'cp_worker'], true) || CentralConnection::database() !== $db) {
            throw new WireError('control_plane_unavailable', 503, 'Quota commands require the verified Control Plane connection.', true);
        }
        $direct = $this->database->verifiedControlPlane(direct: true);
        if ($direct !== CentralConnection::database(direct: true) || TransactionState::isOpen($direct)) {
            throw new WireError('control_plane_unavailable', 503, 'The quota storage connection does not match the control database.', true);
        }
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
