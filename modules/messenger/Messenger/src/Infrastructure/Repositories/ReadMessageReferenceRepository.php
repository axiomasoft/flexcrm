<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use FlexCrm\Modules\Messenger\Application\Dtos\ReadMessageReferenceInput;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class ReadMessageReferenceRepository
{
    public function __construct(private DatabaseManager $database) {}

    public function subject(string $company, string $channel): ?EntityReference
    {
        $row = $this->connection()->table('messenger.entity_channels as binding')
            ->join('messenger.chatom_ent_channels as channel', 'channel.id', '=', 'binding.chatom_channel_id')
            ->where('binding.company_id', $company)->where('binding.chatom_channel_id', $channel)
            ->where('binding.status', 'active')->whereNull('channel.deleted_at')->useWritePdo()
            ->first(['binding.entity_type', 'binding.entity_id']);

        return $row ? new EntityReference($row->entity_type, $row->entity_id) : null;
    }

    /** Requires the locked channel grant. Never select body, attachments or even the sender. */
    public function visible(ReadMessageReferenceInput $input, int $floor = 0): bool
    {
        $table = match ($input->space) {
            'messenger' => 'messenger.chatom_msg_messages',
            'entity_discussions' => 'messenger.chatom_ent_messages',
        };

        return $this->connection()->table($table)->useWritePdo()
            ->where('channel_id', $input->channelId)->where('id', $input->messageId)
            ->where('position', '>', $floor)->whereNull('deleted_at')
            ->whereIn('status', ['sent', 'delivered', 'read'])
            ->lock('FOR SHARE NOWAIT')->first(['id']) !== null;
    }

    private function connection(): Connection
    {
        $db = $this->database->connection('pgsql');
        if (!$db->transactionLevel()) {
            throw new LogicException('A message reference requires a tenant transaction.');
        }

        return $db;
    }
}
