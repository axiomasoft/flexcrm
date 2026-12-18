<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use Chatom\Documents\Data\MessageDocument;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Infrastructure\Workspace\Discussions;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class PgMemberlessChat implements SpaceChatGateway
{
    private const array MESSAGE_FIELDS = [
        'id', 'channel_id', 'sender_id', 'sender_type', 'body', 'position',
        'client_message_id', 'reply_to_id', 'extra_data', 'created_at',
    ];
    public function __construct(private DatabaseManager $database) {}

    public function createEntityChannel(string $actorId, ?string $company = null, ?EntityReference $entity = null): string
    {
        if ($company !== null && $entity !== null && ($entity->type === 'task' || ($entity->type === 'company' && $entity->id === $company))) {
            Discussions::ensureBoundChannel($this->connection(), $company, $actorId, $entity->type, $entity->id);

            return $entity->id;
        }
        $row = $this->connection()->selectOne(<<<'SQL'
            INSERT INTO messenger.chatom_ent_channels (id, type, created_by_type, created_by_id, created_at, updated_at)
            VALUES (pg_catalog.uuidv7(), 'entity_bound', 'user', ?, now(), now())
            RETURNING id
            SQL, [$actorId], useReadPdo: false);

        return $row->id;
    }

    public function history(string $space, string $channelId, ?string $cursor): array
    {
        [, $messages] = $this->tables($space);
        $query = $this->connection()->table($messages)->useWritePdo()->where('channel_id', $channelId)
            ->whereNull('deleted_at')->whereIn('status', ['sent', 'delivered', 'read'])->orderByDesc('position')->limit(51);
        if ($cursor !== null) {
            $position = filter_var($cursor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($position === false) {
                throw new DomainProblem(ProblemCategory::Validation, 'messenger.validation_failed', 'Cursor validation failed.', legacyCode: 'validation_failed');
            }
            $query->where('position', '<', $position);
        }
        $rows = $query->get(self::MESSAGE_FIELDS)->all();
        $items = array_map($this->project(...), array_slice($rows, 0, 50));

        return ['items' => $items, 'next_cursor' => count($rows) > 50 ? (string) $items[49]['position'] : null];
    }

    public function sendToSpace(string $space, string $actorId, string $channelId, string $body, string $clientId, array $metadata = [], ?string $replyTo = null): array
    {
        [$channels, $messages] = $this->tables($space);
        $db = $this->connection();
        $channel = $db->table($channels)->useWritePdo()->where('id', $channelId)->whereNull('deleted_at')
            ->whereNull('archived_at')->whereNull('locked_at')->where('frozen', false)->lockForUpdate()
            ->first(['next_message_position']);
        if ($channel === null) {
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.channel_unavailable', 'Channel is unavailable.', legacyCode: 'channel_unavailable');
        }

        $existing = $db->table($messages)->useWritePdo()->where('channel_id', $channelId)->where('sender_type', 'user')
            ->where('sender_id', $actorId)->where('client_message_id', $clientId)
            ->first([...self::MESSAGE_FIELDS, 'deleted_at', 'status']);
        if ($existing !== null) {
            if ($existing->deleted_at !== null || !in_array($existing->status, ['sent', 'delivered', 'read'], true) || $existing->body !== $body || $existing->reply_to_id !== $replyTo) {
                throw new DomainProblem(ProblemCategory::Conflict, 'messenger.message_replay_conflict', 'Message client_message_id replay conflict.', legacyCode: 'message_replay_conflict');
            }

            return $this->project($existing);
        }

        if ($replyTo !== null && $db->table($messages)->where('id', $replyTo)->where('channel_id', $channelId)
            ->whereNull('deleted_at')->whereIn('status', ['sent', 'delivered', 'read'])->lock('FOR SHARE')->first(['id']) === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'messenger.message_not_found', 'Message not found.');
        }

        $document = MessageDocument::fromPlainText($body)->toArray();
        if (isset($metadata['content']['kind'])) {
            $document['kind'] = $metadata['content']['kind'];
        }
        // Table identifiers come exclusively from the closed space map.
        $message = $db->selectOne(<<<SQL
            INSERT INTO {$messages} (id, channel_id, position, position_source, sender_type, sender_id, type, status,
                silent, content, body, client_message_id, extra_data, reply_to_id, created_at, updated_at)
            VALUES (pg_catalog.uuidv7(), ?, ?, 'commit', 'user', ?, 'regular', 'sent', true, ?::json, ?, ?, ?::json, ?, now(), now())
            RETURNING id, channel_id, sender_id, sender_type, body, position, client_message_id, reply_to_id, extra_data, created_at
            SQL, [$channelId, (int) $channel->next_message_position + 1, $actorId, json_encode($document, JSON_THROW_ON_ERROR),
            $body, $clientId, $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR), $replyTo], useReadPdo: false);
        $db->table($channels)->where('id', $channelId)->update([
            'next_message_position' => $message->position, 'last_message_id' => $message->id,
            'last_message_at' => $message->created_at, 'updated_at' => $message->created_at,
        ]);

        return $this->project($message);
    }

    private function connection(): Connection
    {
        $db = $this->database->connection('pgsql');
        Discussions::assertTransaction($db);

        return $db;
    }

    private function tables(string $space): array
    {
        return match ($space) {
            'entity_discussions' => ['messenger.chatom_ent_channels', 'messenger.chatom_ent_messages'],
            'omnichannel' => ['messenger.chatom_omni_channels', 'messenger.chatom_omni_messages'],
            default => throw new LogicException('Unknown memberless Chatom space.'),
        };
    }

    private function project(object $row): array
    {
        return [
            'id' => $row->id, 'channel_id' => $row->channel_id, 'sender_id' => $row->sender_id,
            'sender_type' => $row->sender_type, 'client_message_id' => $row->client_message_id,
            'reply_to_id' => $row->reply_to_id, 'body' => $row->body, 'position' => (int) $row->position, 'created_at' => $row->created_at,
            'metadata' => $row->extra_data === null ? [] : json_decode($row->extra_data, true, 8, JSON_THROW_ON_ERROR),
        ];
    }
}
