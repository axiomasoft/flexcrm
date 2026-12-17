<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Outbox;

use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Access\Application\Ports\AccessOutbox;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class OutboxAccessEventPublisher implements AccessOutbox
{
    public function __construct(private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true)) {}

    public function publishRoleChange(
        object $db,
        PreparedAuthorization $auth,
        string $operationId,
        string $traceparent,
        array $payload,
        string $eventType,
        array $consumers,
    ): void {
        assert($db instanceof ConnectionInterface);
        $key = isset($payload['user_id']) ? 'access:user:'.$payload['user_id'] : 'access:role:'.$payload['role_id'];
        $assignment = in_array($eventType, ['access.assignment.granted', 'access.assignment.revoked'], true);
        $sequence = $assignment ? 1 : ($payload['role_revision'] ?? null);
        if ($sequence === null) {
            $sequence = (int) $db->scalar("SELECT pg_catalog.nextval('access.azg_audit_log_id_seq')", [], false);
        }
        $event = $this->outbox->buildEnvelope(
            $operationId, $eventType, 'crm', 'intra_account', $auth->accountId,
            $auth->companyId, 'company', $auth->companyId, 'human', $auth->actorId, $auth->activeRoleId, $key,
            $sequence, $payload['role_revision'] ?? $payload['access_epoch'], $traceparent, $payload,
        );
        $stored = $this->outbox->write($db, $event, $consumers, assignOrderingSequence: $assignment);
        if ($stored->eventId !== $event->eventId) {
            throw new LogicException('The role change was not published.');
        }
    }

    public function publishRoleSwitch(
        object $db,
        string $eventId,
        string $accountId,
        string $companyId,
        string $actorId,
        string $roleId,
        int $sequence,
        int $sessionEpoch,
        string $traceparent,
        array $payload,
        array $consumers,
    ): void {
        assert($db instanceof ConnectionInterface);
        $event = $this->outbox->buildEnvelope(
            $eventId, 'access.active_role.switched', 'crm', 'intra_account',
            $accountId, $companyId, 'company', $companyId, 'human', $actorId, $roleId,
            'access:user:'.$actorId, $sequence, $sessionEpoch, $traceparent, $payload,
        );
        $receipt = $this->outbox->write($db, $event, $consumers);
        if ($receipt->eventId !== $event->eventId) {
            throw new LogicException('The active role change was not published.');
        }
    }
}
