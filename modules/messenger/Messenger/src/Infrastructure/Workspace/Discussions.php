<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Workspace;

use Chatom\Documents\Data\MessageDocument;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use LogicException;

final readonly class Discussions
{
    private const int PAGE_SIZE = 50;

    private const string CHANNELS = 'messenger.chatom_ent_channels';

    private const string MESSAGES = 'messenger.chatom_ent_messages';

    public function __construct(private PostgresConnection $db) {}

    /** Only the admitted directory supplies subjects. No channel ID comes from a browser. */
    public function handle(string $company, string $user, array $subjects, string $action, array $input): array
    {
        return $this->db->transaction(function () use ($company, $user, $subjects, $action, $input) {
            $items = [];
            // Work in the same subject order on concurrent Workspace lists.
            usort($subjects, static fn (array $a, array $b): int => [$a['kind'], $a['id']] <=> [$b['kind'], $b['id']]);
            foreach ($subjects as $subject) {
                if ($subject['kind'] === 'project') {
                    $channel = $subject['channel'];
                    $this->db->table(self::CHANNELS)->insertOrIgnore([
                        'id' => $channel, 'type' => 'entity_bound', 'title' => $subject['title'],
                        'created_by_type' => 'user', 'created_by_id' => $user, 'created_at' => now(), 'updated_at' => now(),
                        'extra_data' => json_encode(['company' => $company, 'kind' => 'project', 'id' => $subject['id']], JSON_THROW_ON_ERROR),
                    ]);
                } else {
                    $channel = $this->subjectChannel($company, $user, $subject);
                    if ($channel === null) {
                        continue;
                    }
                }
                $items[$channel] = $subject;
            }

            $channels = $this->db->table(self::CHANNELS.' as c')->leftJoin(self::MESSAGES.' as m', 'm.id', '=', 'c.last_message_id')
                ->whereIn('c.id', array_keys($items))->whereNull('c.deleted_at')->whereNull('c.archived_at')
                ->where('c.type', 'entity_bound')
                ->orderByRaw('c.last_message_at desc nulls last, c.created_at desc')->get([
                    'c.id', 'c.extra_data', 'c.last_message_at', 'c.frozen', 'c.locked_at', 'm.body', 'm.deleted_at', 'm.status',
                ])->filter(static function (object $channel) use ($items, $company): bool {
                    $subject = $items[$channel->id];
                    $meta = $channel->extra_data === null ? null : json_decode($channel->extra_data, true, flags: JSON_THROW_ON_ERROR);
                    if ($meta === null) {
                        // An existing owner binding can predate Workspace metadata.
                        return $subject['kind'] !== 'project';
                    }

                    return ($meta['company'] ?? null) === $company && ($meta['kind'] ?? null) === $subject['kind']
                        && ($meta['id'] ?? null) === $subject['id'];
                });
            $threads = [];
            foreach ($channels as $channel) {
                $subject = $items[$channel->id];
                $threads[] = ['id' => $subject['id'], 'title' => $subject['title'], 'kind' => $subject['kind'],
                    'preview' => ! $channel->deleted_at && $channel->status === 'sent' ? mb_substr($channel->body, 0, 120) : null,
                    'at' => $channel->last_message_at];
            }
            if ($action === 'threads') {
                return ['threads' => $threads];
            }
            $channel = $channels->first() ?? abort(404);
            if ($action === 'send') {
                abort_if($channel->frozen || $channel->locked_at, 403);
                $this->append($company, $items[$channel->id], $channel->id, 'user', $user, trim($input['text']), $input['client_id']);
            }
            $query = $this->db->table(self::MESSAGES)->where('channel_id', $channel->id)
                ->whereNull('deleted_at')->where('status', 'sent');
            if (isset($input['before'])) {
                $query->where('position', '<', $input['before']);
            }
            $page = $query->orderByDesc('position')->limit(self::PAGE_SIZE + 1)
                ->get(['id', 'sender_id', 'sender_type', 'body', 'created_at', 'position']);
            $messages = $page->take(self::PAGE_SIZE)->reverse()->values();

            return ['messages' => $messages, 'before' => $page->count() > self::PAGE_SIZE ? $messages->first()->position : null];
        });
    }

    public static function assertTransaction(Connection $db): void
    {
        if ($db->transactionLevel() === 0) {
            throw new LogicException('Memberless spaces require the host ACL transaction.');
        }
    }

    public static function lockSubject(Connection $db, string $company, string $kind, string $id): void
    {
        self::assertTransaction($db);
        $lock = $db->selectOne('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0)) AS acquired',
            ["comms:ent_ch:{$company}:entity_discussions:{$kind}:{$id}"], useReadPdo: false);
        if ($lock->acquired !== true) {
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.entity_provisioning_busy', 'Discussion is being updated.');
        }
    }

    /** Caller holds the subject lock and has checked the owner binding. Returns whether the channel was created. */
    public static function ensureBoundChannel(Connection $db, string $company, string $actor, string $kind, string $id, ?string $title = null): bool
    {
        self::assertTransaction($db);
        $metadata = ['company' => $company, 'kind' => $kind, 'id' => $id];
        $table = $db->table('messenger.chatom_ent_channels');
        $created = $table->insertOrIgnore([
            'id' => $id, 'type' => 'entity_bound', 'title' => $title, 'created_by_type' => 'user', 'created_by_id' => $actor,
            'created_at' => now(), 'updated_at' => now(), 'extra_data' => json_encode($metadata, JSON_THROW_ON_ERROR),
        ]);
        $channel = $table->where('id', $id)->useWritePdo()->lock('FOR SHARE')->first(['type', 'deleted_at', 'extra_data']);
        $data = $channel?->extra_data === null ? null : json_decode($channel->extra_data, true, flags: JSON_THROW_ON_ERROR);
        if ($channel === null || $channel->type !== 'entity_bound' || $channel->deleted_at !== null
            || !is_array($data) || array_intersect_key($data, $metadata) != $metadata) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.entity_access_denied', 'Entity discussion access denied.');
        }

        return $created === 1;
    }

    /** The search insert stages one realtime intent. The channel position is serialized by the sender. */
    public static function recordMessage(Connection $db, string $company, string $kind, string $id, string $channel, array $message): bool
    {
        self::assertTransaction($db);
        $inserted = $db->affectingStatement(<<<'SQL'
            INSERT INTO messenger.msg_search_index
                (message_id, company_id, space_key, chatom_channel_id, entity_type, entity_id, sender_id,
                 visibility_scope, message_visibility, body_normalized, message_created_at)
            VALUES (?, ?, 'entity_discussions', ?, ?, ?, ?, 'company_private', 'internal_team', ?, ?)
            ON CONFLICT (message_id) DO NOTHING
            SQL, [$message['id'], $company, $channel, $kind, $id, $message['sender_id'],
            mb_strtolower($message['body']), $message['created_at']]);
        if ($inserted === 0) {
            return false;
        }
        $db->update(<<<'SQL'
            UPDATE messenger.entity_channels SET
                last_message_seq = GREATEST(last_message_seq, ?),
                last_message_at = GREATEST(last_message_at, ?::timestamptz),
                active_msg_count = active_msg_count + CASE WHEN last_message_seq < ? THEN 1 ELSE 0 END
            WHERE company_id = ? AND chatom_channel_id = ?
            SQL, [$message['position'], $message['created_at'], $message['position'], $company, $channel]);

        return true;
    }

    private function subjectChannel(string $company, string $user, array $subject): ?string
    {
        ['kind' => $kind, 'id' => $id] = $subject;
        abort_unless($kind === 'task' || ($kind === 'company' && $id === $company), 404);
        try {
            self::lockSubject($this->db, $company, $kind, $id);
        } catch (DomainProblem $problem) {
            abort($problem->httpStatus());
        }
        $binding = $this->db->table('messenger.entity_channels')->where('company_id', $company)
            ->where('space_key', 'entity_discussions')->where('entity_type', $kind)->where('entity_id', $id)
            ->lock('FOR SHARE')->first(['chatom_channel_id', 'status', 'channel_mode']);
        if ($binding !== null) {
            if ($binding->status !== 'active' || $binding->channel_mode !== 'normal') {
                return null;
            }
            $channel = $binding->chatom_channel_id;
            $state = $this->db->table('messenger.entity_subscriptions')->where('company_id', $company)
                ->where('chatom_channel_id', $channel)->where('user_id', $user)->value('binding_state');

            return $state === null || $state === 'active' ? $channel : null;
        }
        try {
            $created = self::ensureBoundChannel($this->db, $company, $user, $kind, $id, $subject['title']);
        } catch (DomainProblem $problem) {
            abort($problem->httpStatus());
        }
        $this->db->table('messenger.entity_channels')->insert([
            'company_id' => $company, 'entity_type' => $kind, 'entity_id' => $id, 'chatom_channel_id' => $id,
        ]);
        if ($created && $kind === 'company') {
            $this->append($company, $subject, $id, 'system', $company, 'Добро пожаловать в FlexCRM! Это общий чат компании. Здесь можно обсудить новости и задать вопрос коллегам.', $id);
        }

        return $id;
    }

    private function append(string $company, array $subject, string $channel, string $type, string $sender, string $body, string $client): void
    {
        $row = $this->db->table(self::CHANNELS)->where('id', $channel)->lockForUpdate()->first();
        abort_if(! $row || $row->deleted_at || $row->archived_at || $row->frozen || $row->locked_at, 403);
        $key = ['channel_id' => $channel, 'sender_type' => $type, 'sender_id' => $sender, 'client_message_id' => $client];
        $prior = $this->db->table(self::MESSAGES)->where($key)->first(['body', 'reply_to_id', 'status', 'deleted_at']);
        if ($prior) {
            abort_unless($prior->body === $body && $prior->reply_to_id === null && $prior->deleted_at === null
                && in_array($prior->status, ['sent', 'delivered', 'read'], true), 409);

            return;
        }
        $id = UuidV7::generate();
        $now = now();
        $position = $row->next_message_position + 1;
        $this->db->table(self::MESSAGES)->insert($key + [
            'id' => $id, 'position' => $position, 'position_source' => 'commit', 'type' => 'text', 'body' => $body,
            'content' => json_encode(MessageDocument::fromPlainText($body)->toArray(), JSON_THROW_ON_ERROR),
            'status' => 'sent', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table(self::CHANNELS)->where('id', $channel)->update([
            'next_message_position' => $position, 'last_message_id' => $id, 'last_message_at' => $now, 'updated_at' => $now,
        ]);
        if ($subject['kind'] !== 'project') {
            self::recordMessage($this->db, $company, $subject['kind'], $subject['id'], $channel, [
                'id' => $id, 'sender_id' => $sender, 'body' => $body, 'position' => $position, 'created_at' => $now,
            ]);
        }
    }
}
