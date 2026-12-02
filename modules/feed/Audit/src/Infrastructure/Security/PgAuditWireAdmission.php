<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\PgAccessEpochFence;
use FlexChassis\Wire\Server\PolicyEpochDriftException;
use FlexChassis\Wire\Server\WireActiveSession;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Audit\Domain\AuditEventNames;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

final readonly class PgAuditWireAdmission implements AuditWireAdmission
{
    public function __construct(private ConnectionInterface $db, private CellProcessScope $scopes,
        private PgAccessEpochFence $fence) {}

    public function scopeFor(WireCall $call): ScopeContext
    {
        $input = $call->payload();
        if ($call->operationId !== $call->idempotencyKey) {
            throw new WireError('invalid_audit_operation', 422, 'Audit requires the operation ID as the signed idempotency key.');
        }
        try {
            AuditEventNames::requireWireEvent($call->context->issuerCell, $input->action ?? null, $input->entity_type ?? null);
        } catch (InvalidArgumentException) {
            throw new WireError('invalid_audit_record', 422, 'Invalid audit action or entity type.');
        }
        WireActiveSession::from($input->session_key ?? null, $input->channel ?? null, deniedErrorCode: 'audit_session_denied');

        return $this->scopes->forIdentity($call->context, [$call->context->scopeId],
            min(50, $call->deadline->statementTimeoutMs()));
    }

    public function authorize(WireCall $call, ScopeContext $scope): AuthzSnapshot
    {
        $identity = $call->context;
        $snapshot = new AuthzSnapshot($identity->policyEpoch, $identity->roleRevision, $identity->accessEpoch, $identity->orgEpoch);
        try {
            TenantSqlTransaction::run($this->db, $scope, fn (ConnectionInterface $db) => $this->assertCurrent($db, $call, $snapshot));
        } catch (PolicyEpochDriftException) {
            throw new WireError('audit_session_denied', 403, 'The audit role session is no longer current.');
        }

        return $snapshot;
    }

    public function assertCurrent(ConnectionInterface $transaction, WireCall $call, AuthzSnapshot $snapshot): void
    {
        $input = $call->payload();
        $session = WireActiveSession::from($input->session_key ?? null, $input->channel ?? null, deniedErrorCode: 'audit_session_denied');
        $this->fence->assertCurrent($transaction, $call->context, $session, $snapshot);
    }
}
