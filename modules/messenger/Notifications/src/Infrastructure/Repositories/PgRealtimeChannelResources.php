<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use FlexCrm\Modules\Notifications\Application\Ports\RealtimeChannelResources;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class PgRealtimeChannelResources implements RealtimeChannelResources
{
    public function __construct(private DatabaseManager $database) {}

    /** @return array{entity_type: string, entity_id: string}|null */
    public function entity(string $company, string $channel, int $version): ?array
    {
        $row = $this->database->connection('pgsql')->selectOne(
            "SELECT entity_type, entity_id FROM messenger.msg_entity_channels
             WHERE company_id = ? AND chatom_channel_id = ? AND acl_version = ? AND status = 'active' LIMIT 1",
            [$company, $channel, $version],
            false,
        );

        return $row === null ? null : ['entity_type' => $row->entity_type, 'entity_id' => $row->entity_id];
    }

    public function delta(string $space, string $channel, ?string $after): ?array
    {
        $db = $this->database->connection('pgsql');
        if ($db->transactionLevel() !== 1) {
            throw new LogicException('Message sync requires a bound ACL transaction.');
        }
        $table = match ($space) {
            'msg' => 'messenger.chatom_msg_messages',
            'ent' => 'messenger.chatom_ent_messages',
            'omni' => 'messenger.chatom_omni_messages',
        };
        $visible = $space === 'msg' ? <<<'SQL'
            AND position > COALESCE((SELECT history_floor FROM messenger.msg_channel_history_floors
                WHERE channel_id = messages.channel_id
                  AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)), 0)
            SQL : '';
        if ($after !== null) {
            $cursor = $db->selectOne(
                "SELECT position FROM {$table} AS messages
                 WHERE channel_id = ? AND deleted_at IS NULL AND status IN ('sent', 'delivered', 'read') {$visible} AND id = ? LIMIT 1",
                [$channel, $after],
                false,
            );
            if ($cursor === null) {
                return null;
            }
            $rows = $db->select(
                "SELECT id, channel_id, sender_id, body, position, created_at FROM {$table} AS messages
                 WHERE channel_id = ? AND deleted_at IS NULL AND status IN ('sent', 'delivered', 'read') {$visible} AND position > ?
                 ORDER BY position LIMIT 201",
                [$channel, $cursor->position],
                false,
            );
        } else {
            $rows = $db->select(
                "SELECT id, channel_id, sender_id, body, position, created_at FROM {$table} AS messages
                 WHERE channel_id = ? AND deleted_at IS NULL AND status IN ('sent', 'delivered', 'read') {$visible}
                 ORDER BY position LIMIT 201",
                [$channel],
                false,
            );
        }

        return count($rows) > 200 ? null : $rows;
    }

    public function member(string $type, string $resource): bool
    {
        return $this->database->connection('pgsql')->scalar('SELECT notifications.can_subscribe_realtime_scope_v1(?, ?)',
            [$type, $resource], false) === true;
    }
}
