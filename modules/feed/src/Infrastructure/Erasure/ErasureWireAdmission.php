<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Erasure;

use Closure;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Server\{AuthorizerInterface, AuthzSnapshot, EpochFenceReaderInterface, WireCall};
use FlexChassis\Wire\WireError;
use Illuminate\Database\ConnectionInterface;
use Throwable;

final class ErasureWireAdmission implements AuthorizerInterface, EpochFenceReaderInterface
{
    private ?array $grant = null;

    /**
     * @param Closure(WireCall): ScopeContext $scopeFor
     * @param Closure(ConnectionInterface, WireCall, AuthzSnapshot, array): void $assertFence
     * @param Closure(): array $readGrant
     */
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Closure $scopeFor,
        private readonly Closure $assertFence,
        private readonly Closure $readGrant,
    ) {}

    public function scope(WireCall $call): ScopeContext
    {
        if (!in_array($call->context->issuerCell, ['central', 'crm'], true) || $call->idempotencyKey !== $call->operationId) {
            throw new WireError('erasure_access_denied', 403, 'The Comms erasure command is not admitted.');
        }

        try {
            $this->grant = $this->admitGrant($call);
            $scope = ($this->scopeFor)($call);
            $this->authorize($call, $scope);

            return $scope;
        } catch (Throwable) {
            throw new WireError('erasure_access_denied', 403, 'The Comms erasure command is not admitted.');
        }
    }

    public function authorize(WireCall $call, ScopeContext $scope): AuthzSnapshot
    {
        $identity = $call->context;
        $snapshot = new AuthzSnapshot($identity->policyEpoch, $identity->roleRevision, $identity->accessEpoch, $identity->orgEpoch);
        try {
            TenantSqlTransaction::run($this->db, $scope,
                fn (ConnectionInterface $db) => $this->assertCurrent($db, $call, $snapshot));
        } catch (Throwable) {
            throw new WireError('erasure_access_denied', 403, 'The Comms erasure command is not admitted.');
        }

        return $snapshot;
    }

    public function assertCurrent(ConnectionInterface $transaction, WireCall $call, AuthzSnapshot $snapshot): void
    {
        $grant = $this->grant ?? throw new WireError('erasure_access_denied', 403, 'The Comms erasure command is not admitted.');
        ($this->assertFence)($transaction, $call, $snapshot, $grant);
    }

    private function admitGrant(WireCall $call): array
    {
        $identity = $call->context;
        $grant = ($this->readGrant)();
        $expected = ['account_id' => $identity->accountId, 'company_id' => $identity->companyId,
            'active_role_id' => $identity->activeRoleId, 'actor_id' => $identity->actorId,
            'incarnation' => $identity->incarnation, 'operation_id' => $call->operationId];
        foreach ($expected as $claim => $value) {
            if (($grant[$claim] ?? null) !== $value) {
                throw new WireError('erasure_access_denied', 403, 'The Comms erasure command is not admitted.');
            }
        }
        if (!is_array($grant['permissions'] ?? null) || !in_array('compliance.erasure.manage', $grant['permissions'], true)) {
            throw new WireError('erasure_access_denied', 403, 'The Comms erasure command is not admitted.');
        }

        return $grant;
    }
}
