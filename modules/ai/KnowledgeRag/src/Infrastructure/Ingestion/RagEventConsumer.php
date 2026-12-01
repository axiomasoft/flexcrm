<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure\Ingestion;

use FlexChassis\Outbox\Contracts\{ConsumedDelivery, ConsumerHandlerInterface};
use FlexCrm\Modules\KnowledgeRag\Infrastructure\Database\RagDatabase;
use FlexCrm\Modules\McpHub\Contracts\{McpCallContext, McpDeadline, McpIdentity, McpPrincipal};
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class RagEventConsumer implements ConsumerHandlerInterface
{
    public const string NAME = 'ai.knowledge_rag';

    public function __construct(private RagDatabase $database) {}

    public function consumerName(): string
    {
        return self::NAME;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $event = $delivery->envelope;
        $isFiles = $event->producerCell === 'files' && in_array($event->eventType, [
            'vaulter.node.created', 'vaulter.node.purged', 'vaulter.revision.committed',
            'vaulter.acl.effective_permissions_changed',
        ], true);
        $isThread = in_array($event->producerCell, ['messenger', 'comms'], true)
            && $event->eventType === 'comms.message.posted'
            && ($event->payload['space_key'] ?? null) === 'entity_discussions'
            && ($event->payload['message_kind'] ?? null) === null
            && ($event->payload['message_visibility'] ?? 'internal_team') === 'internal_team';
        if (!$isFiles && !$isThread) {
            return;
        }

        $payload = $event->payload;
        $id = $payload[$isFiles ? 'node_id' : 'message_id'] ?? null;
        if (!is_string($id) || !Str::isUuid($id) || !is_string($event->scopeId)
            || !Str::isUuid($event->scopeId) || !Str::isUuid($event->eventId) || $event->schemaVersion !== 1
            || $event->routingScope !== 'intra_account') {
            throw new RuntimeException('Invalid RAG event identity.');
        }
        $publicKeys = $isFiles ? ['node_id', 'drive_id', 'revision_id', 'sha256'] : ['channel_id', 'message_id', 'acl_version'];
        $metadata = [];
        foreach ($publicKeys as $key) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }
            $value = $payload[$key];
            $valid = match ($key) {
                'sha256' => is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value),
                'acl_version' => is_int($value) && $value > 0,
                default => is_string($value) && Str::isUuid($value),
            };
            if (!$valid) {
                throw new RuntimeException('Invalid RAG event metadata.');
            }
            $metadata[$key] = $value;
        }
        $metadata = json_encode((object) $metadata, JSON_THROW_ON_ERROR);
        $roleId = $event->activeRoleId ?? $event->scopeId;
        $identity = new McpIdentity($event->accountId, (string) config('proxyma.policy.project_defaults.tenant_incarnation'),
            $event->scopeId, 'scoped', $event->actorId ?? $event->scopeId, $roleId, 'rag_worker', 0, 0, 0, 0);
        $context = new McpCallContext(new McpPrincipal($identity, 'system', null, [], [], [], []),
            new McpDeadline(5000, hrtime(true)), $event->traceparent);
        $this->database->run($context, static function (ConnectionInterface $db) use ($event, $id, $metadata): void {
            if ($event->eventType === 'vaulter.node.purged'
                && !$db->scalar("SELECT pg_try_advisory_xact_lock(hashtextextended('ai.rag.source:' || ?::text || ':' || ?::text, 0))",
                    [$event->scopeId, $id], false)) {
                throw new RuntimeException('The RAG source is busy.');
            }
            $new = $db->affectingStatement(<<<'SQL'
                INSERT INTO ai.ai_rag_ingest_intents (company_id, event_id, event_type, source_entity_id, event_payload)
                VALUES (?, ?, ?, ?, ?::jsonb) ON CONFLICT (company_id, event_id) DO NOTHING
                SQL, [$event->scopeId, $event->eventId, $event->eventType, $id, $metadata]);
            if ($new !== 1 || !in_array($event->eventType, ['vaulter.node.purged', 'vaulter.acl.effective_permissions_changed'], true)) {
                return;
            }

            $purge = $event->eventType === 'vaulter.node.purged';
            $db->update(<<<'SQL'
                UPDATE ai.ai_rag_source_bindings
                SET acl_epoch = acl_epoch + 1, source_event_seq = greatest(source_event_seq, ?),
                    is_tombstoned = CASE WHEN ?::boolean THEN true ELSE is_tombstoned END,
                    tombstoned_at = CASE WHEN ?::boolean THEN coalesce(tombstoned_at, clock_timestamp()) ELSE tombstoned_at END
                WHERE company_id = ? AND source_system = 'vaulter' AND source_entity_id = ?
                  AND ((?::boolean AND NOT is_tombstoned) OR source_event_seq < ?)
                SQL, [$event->orderingSeq, $purge, $purge, $event->scopeId, $id, $purge, $event->orderingSeq]);
        });
    }
}
