<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Outbox\Writer\OutboxWriter;
use Illuminate\Database\Connection;

final class IdentityEvents
{
    public const GLOBAL_ACCOUNT = '00000000-0000-0000-0000-000000000000';

    private const GLOBAL_EVENT_ACCOUNT = '00000000-0000-7000-8000-000000000000';

    public function append(Connection $db, string $type, string $identity, array $payload, ?string $account = null, ?string $trace = null): void
    {
        $sequence = $db->selectOne(
            'UPDATE identity.cp_identities SET identity_event_sequence = identity_event_sequence + 1 WHERE id = ? RETURNING identity_event_sequence',
            [$identity], false,
        );
        $writer = new OutboxWriter(rejectFloats: true);
        $event = $writer->buildEnvelope(
            eventId: UuidV7::generate(), eventType: $type, producerCell: 'control-plane', routingScope: 'cross_plane',
            accountId: $account ?? self::GLOBAL_EVENT_ACCOUNT, scopeId: null, originScopeType: 'control_plane', originScopeId: $identity,
            actorType: 'system', actorId: null, activeRoleId: null, orderingKey: 'identity:'.$identity,
            orderingSeq: (int) $sequence->identity_event_sequence, revision: (int) $sequence->identity_event_sequence,
            traceparent: $trace ?? '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01', payload: $payload,
        );
        $consumers = match ($type) {
            'identity.profile.synced' => ['crm-core'],
            'identity.membership.granted' => ['comms-social'],
            'identity.membership.revoked', 'identity.revocation_epoch.bumped' => ['crm-core', 'office-files', 'comms-social', 'ai-gateway'],
        };
        $writer->write($db, $event, $consumers);
    }
}
