<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Wire;

use Closure;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Entitlements\Application\Actions\AssignVerticalSlotAction;
use FlexCrm\Modules\Entitlements\Application\Actions\ExportSnapshotAction;
use FlexCrm\Modules\Entitlements\Application\Actions\SyncSnapshotAction;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotActionResult;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireIdentity;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireRequestContext;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Repositories\SnapshotStore;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\Connection;
use JsonException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final readonly class EntitlementsWireEndpoint
{
    public const string PREFIX = '/internal/v1/entitlements/';
    private const array READ_CALLERS = ['crm', 'files', 'messenger', 'feed', 'ai'];

    public function __construct(
        private WireProtocol $wire,
        private DatabaseManager $connections,
        private CentralDatabase $database,
        private Connection|Closure $nonceStore,
        private SnapshotStore $store,
        private ExportSnapshotAction $exportAction,
        private SyncSnapshotAction $syncAction,
        private AssignVerticalSlotAction $assignSlotAction,
        private LoggerInterface $log,
        private ?PresetCapabilityLookup $capabilityLookup = null,
    ) {}

    public function handle(Request $request): Response
    {
        foreach ($this->connections->getConnections() as $connection) {
            if (TransactionState::isOpen($connection)) {
                return $this->http($this->wire->badRequest(new WireError('wire_inside_transaction', 503, 'Entitlement Wire requires Tx0.', true)));
            }
        }
        $wireRequest = new WireRequest($request->method(), $request->getPathInfo(), $request->headers->all(), $request->getContent());
        try {
            $operation = $this->operation($wireRequest->path);
            if (strlen($wireRequest->body) > 4096) {
                throw new WireError('entitlement_request_too_large', 413, 'Entitlement Wire request exceeds its maximum size.');
            }
            $call = $this->wire->verifyRequest($wireRequest, $operation);
        } catch (WireError $error) {
            return $this->http($this->wire->rejectRequest($wireRequest, $error));
        }

        try {
            $this->guard($call);
            $actionResult = $this->dispatch($call, $request);
            $call->deadline->statementTimeoutMs();
            $data = json_decode($actionResult->envelopeJson, false, flags: JSON_THROW_ON_ERROR);
            $result = WireResult::applied($data, revision: $actionResult->policyEpoch);
            if ($actionResult->replayed) {
                $result = $result->asReplay();
            }
        } catch (DomainProblem $problem) {
            $result = $this->wire->failure(
                new WireError($problem->errorCode, $problem->httpStatus(), $problem->getMessage(), $problem->isRetryable(), $problem->retryAfterSeconds),
                $call->traceparent,
            );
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

        try {
            return $this->http($this->wire->response($call, $result));
        } catch (RuntimeException|JsonException $failure) {
            $this->log->error('Entitlement Wire receipt signing unavailable', ['operation_id' => $call->operationId, 'exception' => $failure]);

            return $this->http($this->wire->badRequest(new WireError(
                'entitlement_snapshot_stale', 503, 'Entitlement receipt signing unavailable.', true,
            )));
        }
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
        if (!in_array($context->issuerCell, $call->operation->mutation ? ['crm'] : self::READ_CALLERS, true)
            || ($call->operation->mutation && ($call->payload()->account_id ?? null) !== $context->accountId)
            || (!$call->operation->mutation && $call->operation->path !== self::PREFIX.$context->accountId.'/snapshot')) {
            throw new WireError('invalid_tenant_binding', 403, 'Wire context is outside the entitlement operation scope.');
        }
        $this->store->assertActiveBinding($this->database->verified(), $call);
        if (!$call->operation->mutation) {
            return;
        }
        $redis = $this->nonceStore instanceof Closure ? ($this->nonceStore)() : $this->nonceStore;
        if (!$redis->set('ent:wire:nonce:'.$context->issuerCell.':'.$context->nonce, '1', 'EX', 65, 'NX')) {
            throw new WireError('wire_replay_detected', 409, 'Wire request nonce was already used.');
        }
    }

    private function dispatch(WireCall $call, Request $request): SnapshotActionResult
    {
        $payload = $call->payload();
        $deadline = new WireDeadlineAdapter($call->deadline);
        $capabilities = ($this->capabilityLookup ?? new PresetCapabilityLookup())
            ->forRoleSlug($call->context->activeRoleSlug);
        $wireContext = new SnapshotWireRequestContext(
            $call->context->accountId,
            $call->context->incarnation,
            $call->context->actorId,
            $call->context->issuerCell,
            $call->context->activeRoleSlug,
            $call->context->policyEpoch,
            $call->operationId,
            $call->operation->name,
            $call->operation->mutation,
            is_string($payload->slot ?? null) ? $payload->slot : null,
            $capabilities,
        );

        if (!$call->operation->mutation) {
            return $this->exportAction->execute($wireContext, $payload, $request->query('min_epoch'), $deadline);
        }

        $scope = $call->context;
        $command = SnapshotWireIdentity::create(
            $call->operation->name,
            $call->idempotencyKey,
            $scope->incarnation,
            $call->inputHash->value,
            $scope->issuerCell,
            $scope->actorId,
            $scope->scopeId,
            $scope->scopeMode->value,
            $scope->activeRoleId,
            $scope->activeRoleSlug,
        );

        return $call->operation->name === 'cp.entitlements.sync_snapshot'
            ? $this->syncAction->execute($wireContext, $payload, $command, $deadline)
            : $this->assignSlotAction->execute($wireContext, $payload, $command, $deadline);
    }

    private function http(WireResponse $wire): Response
    {
        return new Response($wire->body, $wire->status, $wire->headers);
    }
}
