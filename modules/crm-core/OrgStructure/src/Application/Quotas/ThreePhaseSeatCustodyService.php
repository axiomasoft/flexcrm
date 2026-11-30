<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Quotas;

use Closure;
use FlexChassis\Outbox\Contracts\RemoteCustodyRequest;
use FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexChassis\Outbox\Intent\CustodyDigestMismatchException;
use FlexChassis\Outbox\Intent\CustodyEffectRecord;
use FlexChassis\Outbox\Intent\IntentWorker;
use FlexChassis\Outbox\Intent\RemoteCustodyEffectStore;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgConcurrencyException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgStructureException;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use InvalidArgumentException;
use LogicException;
use PDOException;
use Throwable;

final readonly class ThreePhaseSeatCustodyService implements RemoteCustodyTransportInterface
{
    private const array PATHS = [
        'cp.quotas.acquire_seat' => 'acquire-seat',
        'cp.quotas.release_seat' => 'release-seat',
        'cp.quotas.acquire_capacity' => 'acquire-capacity',
        'cp.quotas.release_capacity' => 'release-capacity',
    ];

    public function __construct(
        private OrgTransactionPort $transactions,
        private PgConnectionResolver $connections,
        private WireClient $wire,
        private WireHeaderConfig $headers,
        private ControlPlaneIdentityWireClient $identity,
        private RemoteCustodyEffectStore $effects = new RemoteCustodyEffectStore(rejectFloats: true),
    ) {}

    /**
     * Reuse the same logical command key after an unknown outcome. The local staging
     * callback persists local state needed for a retry. Returns true when local finalization commits.
     *
     * @param array<string, mixed> $claims
     * @param Closure(string): void $stageLocal Receives the durable operation ID.
     * @param Closure(string, string): void $finalizeLocal Receives the operation ID and allocation reference.
     */
    public function acquire(
        array $claims, string $key, string $metric, ?string $holder, JcsDigest $localInput,
        Closure $stageLocal, Closure $finalizeLocal,
        ?WireDeadlineBudget $deadline = null,
    ): bool {
        $this->wire->refuseInsideTransaction();
        $context = WireContext::fromClaims($claims, $this->headers, accountLevel: true);
        if (($holder === null ? $metric !== 'org.companies.max' : preg_match(WireContext::UUID_V7, $holder) !== 1)
            || preg_match('/\A[A-Za-z0-9:._-]{1,128}\z/', $key) !== 1
            || !in_array($metric, ['org.seats.max', 'org.companies.max'], true)) {
            throw new InvalidArgumentException('Invalid tenant occupancy operation.');
        }

        $seat = $metric === 'org.seats.max';
        $acquire = $seat ? 'cp.quotas.acquire_seat' : 'cp.quotas.acquire_capacity';
        $release = $seat ? 'cp.quotas.release_seat' : 'cp.quotas.release_capacity';
        $holderField = $seat ? 'seat_holder_id' : 'resource_id';
        $scopeInput = ['account_id' => $context->accountId, 'metric_key' => $metric];
        $durable = $scopeInput + [$holderField => $holder, 'local_input_digest' => $localInput->value];

        try {
            $record = $this->transactions->run(function () use ($context, $acquire, $key, $durable, $stageLocal): CustodyEffectRecord {
                $effect = $this->lockEffect($context, $acquire, $key, $durable);
                if ($effect->status === 'pending_local') {
                    $stageLocal($effect->operationId);
                    $this->transition($effect, 'submitting', data: $durable);
                }

                return $effect;
            });
        } catch (CustodyDigestMismatchException) {
            throw new WireError('idempotency_payload_mismatch', 409, 'The custody key identifies a different command.');
        }

        if ($record->status === 'completed') {
            return false;
        }
        if ($record->status === 'failed') {
            if ($record->remoteStatus === 402) {
                throw self::quotaExceeded();
            }
            throw new WireError('custody_failed', 409, 'This custody command has already failed.');
        }
        $holder ??= $record->operationId;
        $input = $scopeInput + [$holderField => $holder];
        $receipt = $this->send($acquire, $context, $record->operationId, $seat ? $input : $input + ['delta' => 1], $deadline);
        $result = $receipt->result;
        if ($result->outcome === WireOutcome::NotApplied && $result->status === 402
            && ($result->problem->error_code ?? null) === 'quota_exceeded') {
            $this->transactions->run(function () use ($context, $acquire, $key, $durable, $receipt): void {
                $effect = $this->lockEffect($context, $acquire, $key, $durable);
                if ($effect->status === 'submitting') {
                    $this->transition($effect, 'failed', $receipt, error: 'quota_exceeded');
                }
            });
            throw self::quotaExceeded();
        }
        if ($result->outcome === WireOutcome::NotApplied && ($result->problem->error_code ?? null) === 'command_in_progress') {
            throw new WireError('command_in_progress', 409, 'The occupancy command is in progress.', true, 1);
        }
        $allocation = $result->data->allocation_ref ?? null;
        if ($result->outcome !== WireOutcome::Applied || ($result->data->{$holderField} ?? null) !== $holder
            || !is_string($allocation) || !self::isAllocation($allocation)) {
            throw new WireError('control_plane_unavailable', 503, 'Control Plane could not confirm the allocation.', true);
        }

        try {
            return $this->transactions->run(function () use ($context, $acquire, $key, $durable, $allocation, $finalizeLocal, $receipt): bool {
                $effect = $this->lockEffect($context, $acquire, $key, $durable);
                if ($effect->status === 'completed') {
                    return false;
                }
                $this->requireSubmitting($effect);
                $finalizeLocal($effect->operationId, $allocation);
                $this->transition($effect, 'completed', $receipt, ['allocation_ref' => $allocation]);

                return true;
            });
        } catch (Throwable $error) {
            $failure = self::permanentLocalFailure($error);
            if ($failure === null) {
                throw $error;
            }
            $compensated = $this->transactions->run(function () use ($context, $acquire, $key, $durable, $input, $allocation, $release, $receipt, $failure): bool {
                $effect = $this->lockEffect($context, $acquire, $key, $durable);
                if ($effect->status === 'completed') {
                    return false;
                }
                if ($effect->status === 'failed') {
                    return true;
                }
                $this->requireSubmitting($effect);
                $intent = (new IntentWorker($this, rejectFloats: true))->enqueue(
                    $this->connections->connection(), $context->accountId, $context->companyId, $release,
                    $effect->operationId.':rollback', ['context' => $context->claims(), 'input' => $input + ['allocation_ref' => $allocation]],
                );
                $this->transition($effect, 'failed', $receipt, [
                    'release_operation_id' => $intent->operationId, 'allocation_ref' => $allocation,
                ], $failure);

                return true;
            });
            if ($compensated) {
                throw $error;
            }

            return false;
        }
    }

    private static function permanentLocalFailure(Throwable $error): ?string
    {
        if ($error instanceof PDOException) {
            $state = (string) ($error->errorInfo[0] ?? $error->getCode());
            if (str_starts_with($state, '22') || str_starts_with($state, '23')
                || in_array($state, ['42501', '42P01', '42703', 'P0001'], true)) {
                return 'local_sql_'.strtolower($state);
            }

            return null;
        }
        if ($error instanceof WireError || $error instanceof OrgProblem) {
            return !$error->retryable && $error->status < 500 ? $error->errorCode : null;
        }

        return $error instanceof OrgStructureException && !$error instanceof OrgConcurrencyException
            ? $error->errorCode : null;
    }

    public function dispatch(RemoteCustodyRequest $request): WireReceipt
    {
        if (!in_array($request->intentKind, ['cp.quotas.release_seat', 'cp.quotas.release_capacity'], true)) {
            return $this->identity->dispatch($request);
        }
        $payload = json_decode($request->canonicalPayloadJson, true, flags: JSON_THROW_ON_ERROR);
        // Legacy member-removal intents are still handled by their existing transport.
        if ($request->intentKind === 'cp.quotas.release_seat' && !isset($payload['input']['allocation_ref'])) {
            return $this->identity->dispatch($request);
        }
        $context = WireContext::fromClaims($payload['context'] ?? [], $this->headers, accountLevel: true);
        $input = $payload['input'] ?? null;
        if (!is_array($input) || $request->accountId !== $context->accountId || $request->scopeId !== $context->companyId
            || (array_key_exists('account_id', $input) && $input['account_id'] !== $context->accountId)) {
            throw new WireError('invalid_intent_scope', 403, 'The compensation scope is invalid.');
        }

        return $this->send(
            $request->intentKind,
            $context,
            $request->operationId,
            ['account_id' => $context->accountId] + $input,
            trace: $request->traceparent,
        );
    }

    /** @param array<string, mixed> $input */
    private function send(
        string $kind, WireContext $context, string $operation, array $input, ?WireDeadlineBudget $deadline = null,
        ?string $trace = null,
    ): WireReceipt {
        $this->wire->refuseInsideTransaction();

        return $this->wire->call(
            new WireOperation($kind, 'POST', '/internal/v1/quotas/'.self::PATHS[$kind], accountLevel: true),
            $context, $operation, $operation,
            json_encode($input, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $trace, budget: $deadline,
        );
    }

    /** @param array<string, mixed> $input */
    private function lockEffect(WireContext $context, string $kind, string $key, array $input): CustodyEffectRecord
    {
        $scope = $this->transactions->scope();
        if ($scope->accountId !== $context->accountId || $scope->incarnation !== $context->incarnation
            || $scope->scopeId !== $context->companyId || $scope->actorId !== $context->actorId
            || $scope->scopeMode !== $context->companyMode || $scope->activeRoleId !== $context->activeRoleId
            || $scope->activeRoleSlug !== $context->activeRoleSlug
            || $context->issuerCell !== 'crm-core' || $context->audienceCell !== 'control-plane') {
            throw new WireError('tenant_scope_mismatch', 403, 'The occupancy command does not match the verified tenant scope.');
        }
        if (!$this->transactions->acquireAdvisoryXactLock('org:occupancy:'.$context->accountId.':'.$kind.':'.$key)) {
            throw new WireError('command_in_progress', 409, 'The occupancy command is in progress.', true, 1);
        }

        return $this->effects->prepareOperation($this->connections->connection(), $context->accountId, $context->companyId,
            $kind, $key, $input)['record'];
    }

    /** @param array<string, mixed>|null $data */
    private function transition(
        CustodyEffectRecord $effect, string $target, ?WireReceipt $receipt = null, ?array $data = null, ?string $error = null,
    ): void {
        $transition = $this->effects->finalizeCas(
            $this->connections->connection(), $effect->id, $effect->scopeId, $effect->status, $effect->operationId,
            $target, $receipt?->result->replayed ?? false, $receipt?->result->status, $data, $error,
        );
        if (!$transition->isSucceeded()) {
            throw new LogicException('An occupancy transition lost its transaction fence.');
        }
    }

    private function requireSubmitting(CustodyEffectRecord $effect): void
    {
        if ($effect->status !== 'submitting') {
            throw new WireError('custody_failed', 409, 'The custody command cannot be finalized.');
        }
    }

    private static function quotaExceeded(): WireError
    {
        return new WireError('quota_exceeded', 402, 'The occupancy limit is full.');
    }

    private static function isAllocation(string $ref): bool
    {
        return preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $ref) === 1
            && $ref !== '00000000-0000-0000-0000-000000000000';
    }
}
