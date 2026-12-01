<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\ExternalEgress\Contracts\{GovernedEgressPort, SubmissionReconcilePort};
use FlexCrm\Modules\ExternalEgress\Domain\UnknownReconcileGuard;
use Illuminate\Database\Connection;
use LogicException;
use Proxyma\Contracts\Admission\ClaimActivationAuthority;
use Proxyma\Domain\Execution\{AuthorizedWireRequest, AuthorizedWireSnapshot, ClaimCandidate, CommitLatch, LockedOwnerState,
    LockedTransactionContext, OwnerRef, SealedWire, Uuid};
use Proxyma\Domain\Health\HealthEpochMap;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Contracts\Execution\PhysicalTransport;
use stdClass;
use Throwable;

final readonly class FlexCrmEgressExtensionProvider implements GovernedEgressPort, SubmissionReconcilePort
{
    public function __construct(private ConstructionOwnerAuthority $authority, private GostMtlsTransportConfig $transport,
        private PhysicalTransport $physical) {}

    public function send(WireCall $call, string $permit, string $payload, string $signature, string $thumbprint): array
    {
        $owner = $this->owner($call);
        $row = $this->authority->run($call, fn (Connection $db) => $this->authority->permit($db, $owner, $permit), true);
        UnknownReconcileGuard::assertDispatchable($row->state, $row->attempt_status !== null);
        $digest = hash('sha256', $payload);
        $intent = hash('sha256', $digest.':'.hash('sha256', $signature));
        if (!hash_equals($row->wire_fingerprint, $digest) || !hash_equals($row->intent_hash ?? '', $intent)) {
            throw new WireError('submission_digest_mismatch', 422, 'The package differs from the authorized submission.');
        }

        $start = hrtime(true);
        $deadlineNs = $start + min(15_000, $call->deadline->statementTimeoutMs()) * 1_000_000;
        $wire = $this->transport->prepare($row, $owner, $deadlineNs, $this->timeout($deadlineNs), json_encode([
            'package' => base64_encode($payload), 'signature' => base64_encode($signature),
        ], JSON_THROW_ON_ERROR));
        $sample = hrtime(true);
        $connection = $this->authority->connection();
        $latch = new CommitLatch($this->authority->connectionName(), $call->operationId, $sample);
        $provenance = $this->activation($wire, $connection);
        try {
            [$candidate, $snapshot] = $this->authority->run($call, function (Connection $db) use (
                $owner, $row, $permit, $wire, $thumbprint, $sample, $latch, $provenance, $call, $deadlineNs
            ): array {
                $current = $this->authority->permit($db, $owner, $permit, true);
                UnknownReconcileGuard::assertDispatchable($current->state, $current->attempt_status !== null);
                foreach (['route_revision', 'target_revision', 'endpoint_revision'] as $revision) {
                    if ($current->$revision !== $row->$revision) {
                        throw new WireError('submission_route_changed', 409, 'The authorized route has changed.');
                    }
                }
                $ownerSnapshot = $this->authority->snapshot($owner);
                if ($ownerSnapshot === null || !$this->authority->lockAndValidate($owner, $ownerSnapshot,
                    new LockedTransactionContext($this->authority->connectionName(), $call->operationId, $sample)) instanceof LockedOwnerState) {
                    throw new WireError('submission_owner_lost', 409, 'The submission authorization has expired.');
                }
                $this->authority->requireApproval($db, $call, $owner);
                $health = $this->authority->circuits($db, $current, true);
                foreach ($health as $circuit) {
                    if (!in_array($circuit->state, ['closed', 'unknown'], true)) {
                        throw new WireError('submission_circuit_open', 409, 'The submission circuit is open.');
                    }
                }
                $time = $db->scalar('SELECT clock_timestamp()::text', [], false);
                $now = new DateTimeImmutable($time);
                $expires = new DateTimeImmutable($current->expires_at);
                $latest = $deadlineNs - $wire->request->timeouts->totalWithCleanupMarginNs();
                if ($latest <= hrtime(true) || $expires <= $now->modify('+'.($wire->request->timeouts->totalTimeoutMs + 50).' milliseconds')) {
                    throw WireDeadlineBudget::exceeded();
                }
                $db->table('ai_pxm.pxm_attempts')->insert([
                    'tenant_key' => $owner->tenantKey->value, 'operation_id' => $owner->ownerId, 'permit_id' => $permit,
                    'physical_attempt_id' => $current->physical_attempt_id, 'wire_fingerprint' => $current->wire_fingerprint,
                    'status' => 'authorized', 'authorized_at' => $current->authorized_at,
                    'snapshot' => json_encode(['kind' => 'construction', 'signature_cert_thumbprint' => $thumbprint], JSON_THROW_ON_ERROR),
                ]);
                $fingerprint = $wire->request->fingerprint();
                $permitId = new Uuid($permit);
                $candidate = $latch->issueCandidate($permitId, $wire->request->operationId, $wire->request->physicalAttemptId,
                    $fingerprint, $now, $expires, $db->transactionLevel(), $provenance);
                $snapshot = new AuthorizedWireSnapshot($permitId, $wire->route->id, $wire->route->kind, $wire->route->endpointId,
                    1, $wire->destination, $wire->route->egress, $wire->request->url->origin, 'construction',
                    new HealthEpochMap(array_map(static fn (object $c): int => (int) $c->health_epoch, $health)),
                    $owner, $fingerprint, $latest);
                return [$candidate, $snapshot];
            });
        } catch (Throwable $failure) {
            $latch->markRolledBack();
            throw $failure;
        }

        $latch->markOutermostCommitted($connection->transactionLevel());
        $status = UnknownReconcileGuard::UNKNOWN;
        try {
            $result = $this->physical->sendOnce(AuthorizedWireRequest::activate($candidate, $latch, 0, $wire->request, $snapshot));
            $status = UnknownReconcileGuard::afterSend($result->response?->statusCode, $result->failure !== null);
        } finally {
            $this->complete($call, $owner, $row, $status, $snapshot->healthEpochs);
        }
        return ['status' => $status];
    }

    public function reconcile(WireCall $call, string $permit): string
    {
        $owner = $this->owner($call);
        $row = $this->authority->run($call, fn (Connection $db) => $this->authority->permit($db, $owner, $permit), true);
        if ($row->state === 'completed' && $row->attempt_status === 'completed') {
            return UnknownReconcileGuard::CONFIRMED;
        }
        if ($row->expired !== true) {
            return UnknownReconcileGuard::UNKNOWN;
        }

        // A missing or ambiguous provider response leaves the durable owner in unknown_reconcile.
        $deadline = hrtime(true) + min(5000, $call->deadline->statementTimeoutMs()) * 1_000_000;
        $wire = $this->transport->prepare($row, $owner, $deadline, $this->timeout($deadline), null);
        return $this->transport->lookup($wire, $this->timeout($deadline));
    }

    public function health(WireCall $call, string $provider): array
    {
        $tenant = $call->context->accountId.':'.$call->context->companyId;
        return $this->authority->run($call, function (Connection $db) use ($tenant, $provider): array {
            $row = $db->selectOne(<<<'SQL'
                SELECT r.id AS route_id, t.id AS target_id, p.id AS profile_id, r.tenant_key
                FROM ai_pxm.pxm_routes r
                JOIN ai_pxm.pxm_targets t ON t.tenant_key = r.tenant_key AND t.target_key = r.route_key
                JOIN ai_pxm.pxm_route_profiles p ON p.tenant_key = r.tenant_key AND p.profile_key = 'construction:' || r.route_key
                WHERE r.tenant_key = ? AND r.route_key = ? AND r.enabled AND r.retired_at IS NULL AND t.retired_at IS NULL
                SQL, [$tenant, $provider], false);
            return $row === null ? ['provider' => $provider, 'route' => 'unavailable']
                : ['provider' => $provider] + array_map(static fn (object $c): string => $c->state, $this->authority->circuits($db, $row));
        }, true);
    }

    private function owner(WireCall $call): OwnerRef
    {
        return new OwnerRef(new TenantKey($call->context->accountId.':'.$call->context->companyId),
            'construction_submission', $call->operationId, $call->idempotencyKey
                ?? throw new WireError('invalid_idempotency_key', 400, 'The original submission key is required.'));
    }

    private function complete(WireCall $call, OwnerRef $owner, stdClass $row, string $status, HealthEpochMap $epochs): void
    {
        $this->authority->run($call, function (Connection $db) use ($owner, $row, $status, $epochs): void {
            $success = $status === 'sent';
            $state = $success ? 'completed' : 'unknown_after_authorization';
            $change = ['completed_at' => $success ? $db->raw('clock_timestamp()') : null];
            $scope = ['tenant_key' => $owner->tenantKey->value, 'operation_id' => $owner->ownerId];
            $db->table('ai_pxm.pxm_permits')->where($scope)->where('id', $row->id)
                ->whereIn('state', ['authorized', 'unknown_after_authorization'])->update($change + ['state' => $state]);
            $db->table('ai_pxm.pxm_attempts')->where($scope)->where('permit_id', $row->id)
                ->whereIn('status', ['authorized', 'unknown_after_authorization'])->update($change + ['status' => $state]);
            foreach ($this->authority->circuits($db, $row) as $name => $circuit) {
                if (!isset($circuit->id, $epochs->epochs[$name])) {
                    continue;
                }
                $query = $db->table('ai_pxm.pxm_'.$name.'_health')->where('tenant_key', $row->tenant_key)
                    ->where('id', $circuit->id)->where('health_epoch', $epochs->epochs[$name])->whereIn('state', ['unknown', 'closed']);
                if ($success) {
                    $query->update(['state' => 'closed', 'consecutive_failures' => 0, 'last_success_at' => $db->raw('clock_timestamp()')]);
                    continue;
                }
                $query->update([
                    'consecutive_failures' => $db->raw('consecutive_failures + 1'),
                    'state' => $db->raw("CASE WHEN consecutive_failures >= 4 THEN 'open' ELSE state END"),
                    'health_epoch' => $db->raw('health_epoch + CASE WHEN consecutive_failures >= 4 THEN 1 ELSE 0 END'),
                    'state_version' => $db->raw('state_version + 1'),
                    'open_until' => $db->raw("CASE WHEN consecutive_failures >= 4 THEN clock_timestamp() + interval '30 minutes' ELSE open_until END"),
                    'last_failure_at' => $db->raw('clock_timestamp()'),
                ]);
            }
        });
    }

    private function activation(SealedWire $wire, Connection $db): ClaimActivationAuthority
    {
        return new readonly class($wire, $db) implements ClaimActivationAuthority {
            public function __construct(private SealedWire $wire, private Connection $db) {}
            public function assertActivation(ClaimCandidate $candidate, AuthorizedWireSnapshot $snapshot): void
            {
                $this->assertOutsideTransaction();
                if (!$snapshot->fullFingerprint->equals($this->wire->request->fingerprint())) {
                    throw new LogicException('Mismatched Construction send capability.');
                }
            }
            public function assertOutsideTransaction(): void
            {
                if (TransactionState::isOpen($this->db)) {
                    throw new LogicException('Construction transport requires an outermost commit.');
                }
            }
            public function nowMonotonicNs(): int
            {
                return hrtime(true);
            }

            public function lateRefusal(ClaimCandidate $candidate): void {}

            public function preparedWire(ClaimCandidate $candidate): SealedWire
            {
                return $this->wire;
            }
        };
    }

    private function timeout(int $deadline): int
    {
        $timeout = min(10_000, intdiv($deadline - hrtime(true), 1_000_000) - 250);
        return $timeout > 0 ? $timeout : throw WireDeadlineBudget::exceeded();
    }
}
