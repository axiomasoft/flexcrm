<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Outbox;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewBridgeEvents;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use LogicException;

final readonly class OutboxReviewBridgeEvents implements ReviewBridgeEvents
{
    public function __construct(
        private DatabaseManager $database,
        private OutboxWriter $writer = new OutboxWriter(rejectFloats: true),
    ) {}

    public function publish(ScopeContext $scope, array $origin, string $event, string $node, string $anchor, string $digest, int $version): void
    {
        $company = $scope->scopeId ?? throw new LogicException('Review events require a Files company.');
        $db = $this->database->connection('pgsql');
        if ($db->transactionLevel() < 1) {
            throw new LogicException('Review bridge publication must share the review transaction.');
        }

        if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ['files:review:'.$node], false) !== true) {
            throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Another review change is being published.');
        }
        $sequence = (int) $db->scalar("SELECT pg_catalog.nextval('files.editor_pro_bridge_seq'::regclass)", [], false);
        $envelope = $this->writer->buildEnvelope(
            eventId: (string) Str::uuid7(),
            eventType: $event,
            producerCell: 'files',
            routingScope: 'intra_account',
            accountId: $scope->accountId,
            scopeId: $company,
            originScopeType: 'company',
            originScopeId: $company,
            actorType: 'human',
            actorId: $origin['actor'],
            activeRoleId: $origin['role'],
            orderingKey: 'vaulter:node:'.$node,
            orderingSeq: $sequence,
            revision: $version,
            traceparent: $origin['trace'],
            payload: ['node_id' => $node, 'anchor_id' => $anchor, 'actor_id' => $origin['actor'], 'excerpt_hash' => $digest],
        );

        if ($this->writer->write($db, $envelope, ['comms.entity_discussions'])->eventId !== $envelope->eventId) {
            throw new LogicException('The outbox receipt does not match the review event.');
        }
    }
}
