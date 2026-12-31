<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use Illuminate\Database\Connection;

final class IdentityEvents
{
    public const GLOBAL_ACCOUNT = '00000000-0000-0000-0000-000000000000';

    private const GLOBAL_EVENT_ACCOUNT = '00000000-0000-7000-8000-000000000000';

    public function append(Connection $db, string $type, string $identity, array $payload, ?string $account = null, ?string $trace = null): void
    {
        $sequence = $db->selectOne(
            'UPDATE identity.cp_identities SET identity_event_sequence = identity_event_sequence + 1 WHERE id = ? RETURNING identity_event_sequence',
            [$identity],
            false,
        );
        if ($sequence === null || !isset($sequence->identity_event_sequence)) {
            throw IdentityProblems::forCode('identity_proof_unavailable', 503);
        }
        $seq = (int) $sequence->identity_event_sequence;
        $writer = new OutboxWriter(schema: 'cp_integration', rejectFloats: true);
        $event = $writer->buildEnvelope(
            eventId: UuidV7::generate(),
            eventType: $type,
            producerCell: 'central',
            routingScope: 'cross_plane',
            accountId: $account ?? self::GLOBAL_EVENT_ACCOUNT,
            scopeId: null,
            originScopeType: 'control_plane',
            originScopeId: $identity,
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: 'identity:'.$identity,
            orderingSeq: $seq,
            revision: $seq,
            traceparent: $trace ?? '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
            payload: $payload,
        );
        $consumers = match ($type) {
            'identity.profile.synced' => ['crm'],
            'identity.membership.granted' => ['comms'],
            'identity.membership.revoked', 'identity.revocation_epoch.bumped' => ['crm', 'files', 'comms', 'ai'],
        };
        $receipt = $writer->write($db, $event, $consumers);
        if ($receipt->eventId !== $event->eventId) {
            throw IdentityProblems::forCode('identity_proof_unavailable', 503);
        }
    }
}
