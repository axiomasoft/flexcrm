<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Outbox\Writer\OutboxWriter;

final class OutboxFixture
{
    public const string ACCOUNT_A = '0194f3a0-0002-7000-8000-000000000003';

    public const string ACCOUNT_B = '0194f3a0-0002-7000-8000-000000000023';

    public const string COMPANY_A = '0194f3a0-0005-7000-8000-000000000006';

    public const string ACTOR_A = '0194f3a0-0004-7000-8000-000000000005';

    public const string ROLE_A = '0194f3a0-0006-7000-8000-000000000007';

    public const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function envelope(
        string $accountId = self::ACCOUNT_A,
        string $producerCell = 'crm-core',
        string $routingScope = 'intra_account',
        string $eventType = 'crm.deal.stage_changed',
        string $orderingKey = 'deal:0194f3a0-0010-7000-8000-000000000010',
        int $orderingSeq = 1,
        array $payload = ['deal_id' => '0194f3a0-0010-7000-8000-000000000010', 'stage' => 'won'],
        ?DateTimeImmutable $occurredAt = null,
        ?string $eventId = null,
    ): EventEnvelope {
        $writer = new OutboxWriter();

        return $writer->buildEnvelope(
            eventId: $eventId ?? UuidV7::generate(),
            eventType: $eventType,
            producerCell: $producerCell,
            routingScope: $routingScope,
            accountId: $accountId,
            scopeId: $routingScope === 'intra_account' ? self::COMPANY_A : null,
            originScopeType: $routingScope === 'intra_account' ? 'company' : 'control_plane',
            originScopeId: $routingScope === 'intra_account' ? self::COMPANY_A : $accountId,
            actorType: 'human',
            actorId: self::ACTOR_A,
            activeRoleId: self::ROLE_A,
            orderingKey: $orderingKey,
            orderingSeq: $orderingSeq,
            revision: $orderingSeq,
            traceparent: self::TRACEPARENT,
            payload: $payload,
            occurredAt: $occurredAt ?? new DateTimeImmutable('2026-11-30T10:00:00.123000+00:00', new DateTimeZone('UTC')),
        );
    }
}
