<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories\Omnichannel;

use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\OmnichannelMessages;
use FlexCrm\Modules\Messenger\Domain\Omnichannel\OmnichannelMessageKind;
use Illuminate\Database\DatabaseManager;

final readonly class PgOmnichannelMessages implements OmnichannelMessages
{
    public function __construct(private DatabaseManager $database) {}

    public function findBinding(string $company, string $binding): ?object
    {
        return $this->database->connection('pgsql')->table('messenger.msg_omnichannel_bindings')->useWritePdo()
            ->where('company_id', $company)->where('id', $binding)->lock('FOR SHARE')->first([
                'id', 'chatom_channel_id', 'provider', 'customer_service_window_expires_at', 'status',
            ]);
    }

    public function listBindings(string $company, ?string $cursor, int $limit): array
    {
        $query = $this->database->connection('pgsql')->table('messenger.msg_omnichannel_bindings')->useWritePdo()
            ->where('company_id', $company);
        if ($cursor !== null) {
            $query->where('id', '>', $cursor);
        }

        return $query->orderBy('id')->limit($limit)->get([
            'id', 'chatom_channel_id', 'provider', 'external_thread_id', 'status', 'customer_service_window_expires_at',
        ])->all();
    }

    public function project(string $company, array $message, OmnichannelMessageKind $kind): void
    {
        $this->database->connection('pgsql')->statement(<<<'SQL'
            INSERT INTO messenger.msg_search_index
                (message_id, company_id, space_key, chatom_channel_id, sender_id, visibility_scope,
                 message_kind, message_visibility, body_normalized, message_created_at)
            VALUES (?, ?, 'omnichannel', ?, ?, 'company_private', ?, ?, ?, ?)
            ON CONFLICT (message_id) DO NOTHING
            SQL, [$message['id'], $company, $message['channel_id'], $message['sender_id'], $kind->value,
            $kind->searchVisibility(), mb_strtolower($message['body']), $message['created_at']]);
    }

    public function queueReply(string $company, object $binding, array $message): void
    {
        $this->database->connection('pgsql')->statement(<<<'SQL'
            INSERT INTO messenger.msg_omnichannel_delivery_log
                (company_id, binding_id, chatom_message_id, direction, message_kind, provider, external_idempotency_key)
            VALUES (?, ?, ?, 'outbound', 'external_reply', ?, ?)
            ON CONFLICT (company_id, external_idempotency_key) DO NOTHING
            SQL, [$company, $binding->id, $message['id'], $binding->provider, 'reply:'.$message['id']]);
    }
}
