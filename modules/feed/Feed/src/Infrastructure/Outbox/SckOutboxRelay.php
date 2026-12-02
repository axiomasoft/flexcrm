<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Outbox;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Routing\OutboxConsumerNames;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Domain\ValueObjects\FeedRichDocument;
use FlexCrm\Modules\Feed\Infrastructure\FeedWorkerScope;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedDatabase;
use Ramsey\Uuid\Uuid;

/**
 * Idempotent relay from social.sck_outbox ensuring Tx2 host projections
 * (feed_post_meta, feed_stream_entries, feed_announcement_targets, integration.publish_event_v1)
 * recover cleanly if a process crashes between Tx1 (SocKit) and Tx2.
 */
final readonly class SckOutboxRelay
{
    private const string CONSUMER_KEY = 'feed.tx2_projection';

    public function __construct(
        private FeedDatabase $database,
        private FeedTransaction $transaction,
        private FeedWorkerScope $scopes,
        private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true),
        private OutboxConsumerNames $consumerRouting = new OutboxConsumerNames(aliases: ['webhook_outbound' => 'audit.webhook_outbound']),
    ) {}

    public function relayPending(string $companyId, string $accountId, int $limit = 100): int
    {
        $scope = $this->scopes->forCompany($companyId, $accountId);

        return $this->relayBatch($scope, $limit);
    }

    public function relayBatch(ScopeContext $scope, int $limit = 100): int
    {
        return $this->transaction->run($scope, function () use ($scope, $limit): int {
            $db = $this->database->connection();
            $rows = $db->select(<<<'SQL'
                SELECT o.id AS outbox_id, o.event_id, o.envelope, o.deliveries,
                       p.id AS sockit_post_id, p.host_type, p.host_key, p.author_ref, p.body, p.published_at
                FROM social.sck_outbox o
                JOIN social.sck_posts p ON p.id = (o.envelope->'payload'->'post'->>'id')::uuid
                WHERE o.host_key = ? OR split_part(o.host_key, ':', 1) = ?
                ORDER BY o.id
                LIMIT ?
                FOR UPDATE OF o SKIP LOCKED
                SQL, [$scope->scopeId, $scope->scopeId, $limit], false);

            $relayed = 0;
            foreach ($rows as $row) {
                $deliveries = json_decode((string) $row->deliveries, true, flags: JSON_THROW_ON_ERROR);
                if (isset($deliveries[self::CONSUMER_KEY])) {
                    continue;
                }

                $envelope = json_decode((string) $row->envelope, true, flags: JSON_THROW_ON_ERROR);
                $eventType = (string) ($envelope['event_type'] ?? '');
                if (!str_starts_with($eventType, 'posts.')) {
                    continue;
                }

                $postId = (string) $row->sockit_post_id;
                $authorId = str_starts_with((string) $row->author_ref, 'user:')
                    ? substr((string) $row->author_ref, 5)
                    : (string) $row->author_ref;
                $surfaceKind = match ((string) $row->host_type) {
                    'department' => 'dept.feed',
                    'group' => 'group.feed',
                    'holding' => 'holding.feed',
                    default => 'company.feed',
                };
                $groupId = $surfaceKind === 'group.feed' && str_contains((string) $row->host_key, ':')
                    ? substr((string) $row->host_key, 37)
                    : null;
                $company = $surfaceKind === 'holding.feed' ? null : $scope->scopeId;
                $surfaceTarget = $groupId ?? ($company ?? $scope->accountId);
                $bodyPlain = is_string($row->body) ? $row->body : null;
                $document = $bodyPlain === null ? null : json_encode(FeedRichDocument::fromPlainText($bodyPlain)->toArray(), JSON_THROW_ON_ERROR);

                $insertedMeta = $db->affectingStatement(<<<'SQL'
                    INSERT INTO social.feed_post_meta
                        (post_id, company_id, surface_kind, surface_target_id, group_id, kind, requires_ack, author_id, published_at)
                    SELECT ?, ?, ?, ?, ?, 'post', false, ?, COALESCE(?::timestamptz, statement_timestamp())
                    WHERE NOT EXISTS (
                        SELECT 1 FROM social.feed_backend_bindings
                        WHERE entity_kind = 'post' AND driver = 'sockit' AND external_id = ?
                    )
                    ON CONFLICT (post_id) DO NOTHING
                    SQL, [$postId, $company, $surfaceKind, $surfaceTarget, $groupId, $authorId, $row->published_at, $postId]);

                if ($insertedMeta > 0) {
                    $db->insert(<<<'SQL'
                        INSERT INTO social.feed_stream_entries
                            (post_id, company_id, surface_kind, group_id, dept_path, kind, requires_ack,
                             pinned_until, author_id, title, body_plain, body_document, published_at)
                        SELECT post_id, company_id, surface_kind, group_id, dept_path, kind, requires_ack,
                            pinned_until, author_id, ?, ?, ?::jsonb, published_at
                        FROM social.feed_post_meta WHERE post_id = ?
                        ON CONFLICT (post_id) DO NOTHING
                        SQL, [mb_substr($bodyPlain ?? 'Post', 0, 120), $bodyPlain, $document, $postId]);

                    $db->insert(<<<'SQL'
                        INSERT INTO social.feed_backend_bindings (entity_kind, canonical_id, driver, company_id, external_id)
                        VALUES ('post', ?, 'sockit', ?, ?)
                        ON CONFLICT (entity_kind, canonical_id, driver) DO NOTHING
                        SQL, [$postId, $company, $postId]);

                    $outboxId = Uuid::uuid5(Uuid::NAMESPACE_URL, 'flexcrm:sck_outbox:tx2:'.$row->event_id)->toString();
                    $outboxEnvelope = $this->outbox->buildEnvelope(
                        eventId: $outboxId,
                        eventType: 'soc.post.published',
                        producerCell: 'feed',
                        routingScope: 'intra_account',
                        accountId: $scope->accountId,
                        scopeId: $company,
                        originScopeType: $company === null ? 'account' : 'company',
                        originScopeId: $company ?? $scope->accountId,
                        actorType: 'system',
                        actorId: null,
                        activeRoleId: null,
                        orderingKey: 'soc:post:'.$postId,
                        orderingSeq: 1,
                        revision: 1,
                        traceparent: null,
                        payload: [
                            'post_id' => $postId,
                            'kind' => 'post',
                            'requires_ack' => false,
                            'is_mandatory_immediate' => false,
                        ],
                    );
                    $this->outbox->write($db, $outboxEnvelope, [
                        'events_audit',
                        $this->consumerRouting->resolve('webhook_outbound', 'audit.webhook_outbound') ?? 'audit.webhook_outbound',
                    ]);
                }

                $deliveries[self::CONSUMER_KEY] = true;
                $db->table('social.sck_outbox')
                    ->where('id', $row->outbox_id)
                    ->update(['deliveries' => json_encode($deliveries, JSON_THROW_ON_ERROR)]);
                ++$relayed;
            }

            return $relayed;
        });
    }
}
