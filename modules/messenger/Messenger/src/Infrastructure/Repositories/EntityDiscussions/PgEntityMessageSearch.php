<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions;

use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityMessageSearch;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Database\DatabaseManager;

final readonly class PgEntityMessageSearch implements EntityMessageSearch
{
    public function __construct(private DatabaseManager $database) {}

    public function candidates(MessengerAccess $access, string $query, int $limit): array
    {
        return $this->database->connection('pgsql')->select(<<<'SQL'
            SELECT indexed.message_id, channel.entity_type, channel.entity_id, channel.acl_version
            FROM messenger.msg_search_index AS indexed
            JOIN messenger.msg_entity_channels AS channel USING (company_id, chatom_channel_id)
            JOIN messenger.chatom_ent_messages AS message ON message.id = indexed.message_id
                AND message.channel_id = indexed.chatom_channel_id AND message.deleted_at IS NULL AND message.status IN ('sent', 'delivered', 'read')
            WHERE indexed.company_id = ? AND indexed.space_key = 'entity_discussions' AND channel.status = 'active'
              AND (indexed.tsv_ru_en @@ pg_catalog.websearch_to_tsquery('pg_catalog.russian'::regconfig, ?)
                   OR indexed.tsv_ru_en @@ pg_catalog.websearch_to_tsquery('pg_catalog.english'::regconfig, ?))
              AND NOT EXISTS (SELECT 1 FROM messenger.msg_entity_subscriptions AS sub
                WHERE sub.company_id = indexed.company_id AND sub.chatom_channel_id = indexed.chatom_channel_id
                  AND sub.user_id = ? AND sub.binding_state <> 'active')
            ORDER BY indexed.message_created_at DESC, indexed.message_id DESC
            LIMIT ?
            SQL, [$access->companyId, $query, $query, $access->actorId, $limit], useReadPdo: false);
    }

    public function headlines(MessengerAccess $access, string $query, array $approved, int $limit): array
    {
        return $this->database->connection('pgsql')->select(<<<'SQL'
            WITH authorized AS MATERIALIZED (
                SELECT indexed.message_id, indexed.entity_type, indexed.entity_id, indexed.body_normalized, approved.rank
                FROM pg_catalog.jsonb_to_recordset(?::jsonb) AS approved(message_id uuid, acl_version bigint, rank integer)
                JOIN messenger.msg_search_index AS indexed USING (message_id)
                JOIN messenger.msg_entity_channels AS channel USING (company_id, chatom_channel_id)
                JOIN messenger.chatom_ent_messages AS message ON message.id = indexed.message_id
                    AND message.channel_id = indexed.chatom_channel_id AND message.deleted_at IS NULL AND message.status IN ('sent', 'delivered', 'read')
                WHERE indexed.company_id = ? AND indexed.space_key = 'entity_discussions'
                  AND channel.acl_version = approved.acl_version AND channel.status = 'active'
                  AND NOT EXISTS (SELECT 1 FROM messenger.msg_entity_subscriptions AS sub
                    WHERE sub.company_id = indexed.company_id AND sub.chatom_channel_id = indexed.chatom_channel_id
                      AND sub.user_id = ? AND sub.binding_state <> 'active')
                ORDER BY approved.rank
                LIMIT ?
                FOR SHARE OF channel
            )
            SELECT message_id, entity_type, entity_id,
                pg_catalog.ts_headline('pg_catalog.english'::regconfig, body_normalized,
                    pg_catalog.websearch_to_tsquery('pg_catalog.russian'::regconfig, ?) ||
                    pg_catalog.websearch_to_tsquery('pg_catalog.english'::regconfig, ?),
                    'StartSel=[[, StopSel=]], MaxWords=24, MinWords=8') AS snippet
            FROM authorized ORDER BY rank
            SQL, [json_encode($approved, JSON_THROW_ON_ERROR), $access->companyId, $access->actorId, $limit, $query, $query], useReadPdo: false);
    }
}
