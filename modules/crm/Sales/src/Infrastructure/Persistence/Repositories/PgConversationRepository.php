<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\Sales\Application\Conversation\Ports\ConversationRepository;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Conversation\InboundConversation;
use Illuminate\Database\ConnectionInterface;

final class PgConversationRepository implements ConversationRepository
{
    public function page(ConnectionInterface $db, string $company, ?string $department, ?string $after): array
    {
        $filter = $department === null ? '' : ' AND queue_department_id = CAST(? AS uuid)';
        $bindings = $department === null
            ? [$company, $after ?? '00000000-0000-0000-0000-000000000000']
            : [$company, $department, $after ?? '00000000-0000-0000-0000-000000000000'];
        $rows = $db->select(<<<SQL
            SELECT id, channel_type, status, assigned_user_id, version, queue_department_id, match_confidence,
                priority_rank, unread_count, last_message_at, sla_due_at
            FROM crm.crm_conversations
            WHERE company_id = ?{$filter} AND id > CAST(? AS uuid)
            ORDER BY id LIMIT 50
            SQL, $bindings, false);

        return array_map(static fn (object $row): array => (array) $row, $rows);
    }

    public function claimNext(ConnectionInterface $db, string $company, string $actor, ?string $department): ?array
    {
        $filter = $department === null ? '' : ' AND queue_department_id = CAST(? AS uuid)';
        $bindings = $department === null ? [$company, $actor, $company] : [$company, $department, $actor, $company];
        $row = $db->selectOne(<<<SQL
            WITH candidate AS (
                SELECT id FROM crm.crm_conversations
                WHERE company_id = ?{$filter} AND status = 'unassigned'
                ORDER BY priority_rank DESC, sla_due_at ASC NULLS LAST, created_at ASC, id ASC
                FOR UPDATE SKIP LOCKED LIMIT 1
            )
            UPDATE crm.crm_conversations c SET assigned_user_id = ?, status = 'assigned',
                version = c.version + 1, updated_at = pg_catalog.clock_timestamp()
            FROM candidate WHERE c.company_id = ? AND c.id = candidate.id
            RETURNING c.id, c.status, c.assigned_user_id, c.version, c.queue_department_id
            SQL, $bindings, false);

        return $row === null ? null : (array) $row;
    }

    public function claim(ConnectionInterface $db, string $company, string $actor, ?string $department, string $id, int $version): ?array
    {
        $filter = $department === null ? '' : ' AND queue_department_id = CAST(? AS uuid)';
        $updateBindings = $department === null ? [$actor, $company, $id, $version] : [$actor, $company, $id, $department, $version];
        $row = $db->selectOne(<<<SQL
            UPDATE crm.crm_conversations SET assigned_user_id = ?, status = 'assigned',
                version = version + 1, updated_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND id = ?{$filter}
                AND version = ? AND status = 'unassigned'
            RETURNING id, status, assigned_user_id, version, queue_department_id
            SQL, $updateBindings, false);

        if ($row !== null) {
            return (array) $row;
        }
        $existsBindings = $department === null ? [$company, $id] : [$company, $id, $department];
        if ($db->selectOne(<<<SQL
            SELECT id FROM crm.crm_conversations
            WHERE company_id = ? AND id = ?{$filter}
            SQL, $existsBindings, false) === null) {
            return null;
        }

        throw SalesProblems::fromCode('occ_version_drift', 409, 'The conversation changed. Refresh and retry.');
    }

    public function latestForUpdate(ConnectionInterface $db, string $company, InboundConversation $input): ?array
    {
        $lock = $db->selectOne(<<<'SQL'
            SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(
                pg_catalog.jsonb_build_array(CAST(? AS text), CAST(? AS text), CAST(? AS text))::text, 6054
            )) AS acquired
            SQL, [$company, $input->channel->value, $input->threadKey], false);
        if ($lock?->acquired !== true) {
            throw SalesProblems::fromCode('command_in_progress', 409, 'The inbound thread is being resolved.', true);
        }
        $row = $db->selectOne(<<<'SQL'
            SELECT c.id, c.thread_epoch, c.closed_at, c.status, c.last_inbound_at, EXISTS (
                SELECT 1 FROM crm.crm_requests r JOIN crm.crm_deals d
                    ON d.company_id = r.company_id AND d.id = r.converted_deal_id
                WHERE r.company_id = c.company_id AND r.conversation_id = c.id AND d.status IN ('won','lost')
                UNION ALL
                SELECT 1 FROM crm.crm_requests r
                JOIN crm.crm_leads l ON l.company_id = r.company_id AND l.id = r.converted_lead_id
                JOIN crm.crm_deals d ON d.company_id = l.company_id AND d.id = l.converted_deal_id
                WHERE r.company_id = c.company_id AND r.conversation_id = c.id AND d.status IN ('won','lost')
            ) AS has_terminal_deal
            FROM crm.crm_conversations c
            WHERE c.company_id = ? AND c.channel_type = ? AND c.external_thread_key = ?
            ORDER BY c.thread_epoch DESC LIMIT 1 FOR UPDATE OF c
            SQL, [$company, $input->channel->value, $input->threadKey], false);

        return $row === null ? null : (array) $row;
    }

    public function matchContacts(ConnectionInterface $db, string $company, InboundConversation $input): array
    {
        if ($input->identityType === null) {
            return [];
        }

        return array_column($db->select(<<<'SQL'
            SELECT DISTINCT c.id
            FROM crm.crm_contact_channels ch JOIN crm.crm_contacts c ON c.company_id = ch.company_id AND c.id = ch.owner_id
            WHERE ch.company_id = ? AND ch.owner_type = 'contact' AND ch.channel_type = ? AND ch.normalized_value = ?
                AND ch.archived_at IS NULL AND c.archived_at IS NULL
            ORDER BY c.id LIMIT 50
            SQL, [$company, $input->identityType, $input->normalizedIdentity], false), 'id');
    }

    public function start(ConnectionInterface $db, string $company, InboundConversation $input, ?array $previous, array $contacts): array
    {
        $ambiguous = count($contacts) > 1;
        $receivedAt = $input->receivedAt->format('Y-m-d\TH:i:s.uP');
        return (array) $db->selectOne(<<<'SQL'
            INSERT INTO crm.crm_conversations (
                company_id, parent_conversation_id, thread_epoch, channel_type, external_channel_id, external_thread_key,
                chatom_channel_id, status, match_confidence, match_candidates_jsonb, contact_id,
                unread_count, last_message_at, last_inbound_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?, 1, ?, ?)
            RETURNING id, thread_epoch, status, version, match_confidence, contact_id
            SQL, [
                $company, $previous['id'] ?? null, ($previous['thread_epoch'] ?? 0) + 1, $input->channel->value,
                $input->externalChannel, $input->threadKey, $input->chatomChannelId,
                $ambiguous ? 'pending_review' : 'unassigned', $ambiguous ? 'fuzzy' : ($contacts === [] ? 'none' : 'exact'),
                json_encode($ambiguous ? $contacts : [], JSON_THROW_ON_ERROR), $ambiguous ? null : ($contacts[0] ?? null),
                $receivedAt, $receivedAt,
            ], false);
    }

    public function recordInbound(ConnectionInterface $db, string $company, InboundConversation $input, array $current, bool $reopen): array
    {
        $receivedAt = $input->receivedAt->format('Y-m-d\TH:i:s.uP');
        return (array) $db->selectOne(<<<'SQL'
            UPDATE crm.crm_conversations SET unread_count = unread_count + 1,
                last_message_at = GREATEST(last_message_at, CAST(? AS timestamptz)),
                last_inbound_at = GREATEST(last_inbound_at, CAST(? AS timestamptz)),
                status = CASE WHEN ? THEN CASE WHEN assigned_user_id IS NULL THEN 'unassigned' ELSE 'assigned' END ELSE status END,
                closed_at = CASE WHEN ? THEN NULL ELSE closed_at END,
                version = version + 1, updated_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND id = ?
            RETURNING id, thread_epoch, status, version, match_confidence, contact_id,
                (status = 'pending_review') AS needs_disambiguation
            SQL, [$receivedAt, $receivedAt, $reopen, $reopen, $company, $current['id']], false);
    }

    public function rotate(ConnectionInterface $db, string $company, string $department, array $eligibleActors): string
    {
        $db->insert(<<<'SQL'
            INSERT INTO crm.crm_routing_cursors (company_id, queue_department_id) VALUES (?, ?) ON CONFLICT DO NOTHING
            SQL, [$company, $department]);
        $cursor = $db->selectOne(<<<'SQL'
            SELECT last_assigned_user_id FROM crm.crm_routing_cursors
            WHERE company_id = ? AND queue_department_id = ? FOR UPDATE
            SQL, [$company, $department], false);
        $index = array_search($cursor->last_assigned_user_id, $eligibleActors, true);
        $next = $eligibleActors[$index === false ? 0 : ($index + 1) % count($eligibleActors)];
        $db->update(<<<'SQL'
            UPDATE crm.crm_routing_cursors SET last_assigned_user_id = ?, updated_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND queue_department_id = ?
            SQL, [$next, $company, $department]);

        return $next;
    }
}
