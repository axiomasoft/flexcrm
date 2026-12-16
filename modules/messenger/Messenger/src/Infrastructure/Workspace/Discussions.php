<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Workspace;

use Chatom\Documents\Data\MessageDocument;
use FlexChassis\Kernel\Identifiers\UuidV7;
use Illuminate\Database\PostgresConnection;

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
            foreach ($subjects as $subject) {
                $id = $subject['channel'] ?? $subject['id'];
                $items[$id] = $subject;
            }
            $existing = $this->db->table(self::CHANNELS)->whereIn('id', array_keys($items))->pluck('id')->all();
            foreach (array_diff(array_keys($items), $existing) as $channel) {
                $subject = $items[$channel];
                $created = $this->db->table(self::CHANNELS)->insertOrIgnore([
                    'id' => $channel, 'type' => 'entity_bound', 'title' => $subject['title'],
                    'created_by_type' => 'user', 'created_by_id' => $user, 'created_at' => now(), 'updated_at' => now(),
                    'extra_data' => json_encode(['company' => $company, 'kind' => $subject['kind'], 'id' => $subject['id']], JSON_THROW_ON_ERROR),
                ]);
                if (! $created) {
                    continue;
                }
                // Project owns its chat_space_id. The entity binding table covers company and task.
                if ($subject['kind'] !== 'project') {
                    $this->db->table('messenger.entity_channels')->insert([
                        'company_id' => $company, 'entity_type' => $subject['kind'], 'entity_id' => $subject['id'], 'chatom_channel_id' => $channel,
                    ]);
                }
                if ($subject['kind'] === 'company') {
                    $this->append($company, $channel, 'system', $company, 'Добро пожаловать в FlexCRM! Это общий чат компании. Здесь можно обсудить новости и задать вопрос коллегам.', $channel);
                }
            }

            $channels = $this->db->table(self::CHANNELS.' as c')->leftJoin(self::MESSAGES.' as m', 'm.id', '=', 'c.last_message_id')
                ->whereIn('c.id', array_keys($items))->whereNull('c.deleted_at')->whereNull('c.archived_at')
                ->where('c.type', 'entity_bound')->where('c.extra_data->company', $company)
                ->orderByRaw('c.last_message_at desc nulls last, c.created_at desc')->get([
                    'c.id', 'c.extra_data', 'c.last_message_at', 'c.frozen', 'c.locked_at', 'm.body', 'm.deleted_at', 'm.status',
                ]);
            $threads = [];
            foreach ($channels as $channel) {
                $subject = $items[$channel->id];
                $meta = json_decode($channel->extra_data, true, flags: JSON_THROW_ON_ERROR);
                abort_unless($meta['kind'] === $subject['kind'] && $meta['id'] === $subject['id'], 403);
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
                $this->append($company, $channel->id, 'user', $user, trim($input['text']), $input['client_id']);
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

    private function append(string $company, string $channel, string $type, string $sender, string $body, string $client): void
    {
        $row = $this->db->table(self::CHANNELS)->where('id', $channel)->lockForUpdate()->first();
        abort_if(! $row || $row->deleted_at || $row->archived_at || $row->frozen || $row->locked_at, 403);
        $key = ['channel_id' => $channel, 'sender_type' => $type, 'sender_id' => $sender, 'client_message_id' => $client];
        $prior = $this->db->table(self::MESSAGES)->where($key)->first(['body']);
        if ($prior) {
            abort_unless($prior->body === $body, 409);

            return;
        }
        $id = UuidV7::generate();
        $position = $row->next_message_position + 1;
        $this->db->table(self::MESSAGES)->insert($key + [
            'id' => $id, 'position' => $position, 'position_source' => 'commit', 'type' => 'text', 'body' => $body,
            'content' => json_encode(MessageDocument::fromPlainText($body)->toArray(), JSON_THROW_ON_ERROR),
            'status' => 'sent', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->db->table(self::CHANNELS)->where('id', $channel)->update([
            'next_message_position' => $position, 'last_message_id' => $id, 'last_message_at' => now(), 'updated_at' => now(),
        ]);
        $this->db->table('messenger.entity_channels')->where('company_id', $company)->where('chatom_channel_id', $channel)
            ->increment('active_msg_count', 1, ['last_message_at' => now(), 'last_message_seq' => $position]);
    }
}
