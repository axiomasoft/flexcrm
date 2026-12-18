<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository;
use FlexCrm\Modules\Messenger\Domain\AttachmentUpload;
use FlexCrm\Modules\Messenger\Domain\VaulterPointer;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

final readonly class PgAttachmentRepository implements AttachmentRepository
{
    private const string HISTORY_VISIBLE = <<<'SQL'
        message.position > COALESCE((SELECT history_floor FROM messenger.msg_channel_history_floors
            WHERE channel_id = message.channel_id
              AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)), 0)
        SQL;

    private const string INTENTS = 'messenger.msg_attachment_intents';

    public function __construct(private DatabaseManager $database) {}

    public function claim(AttachmentUpload $upload, string $actor, ?string $company, array $file): array
    {
        $database = $this->database->connection('pgsql');
        $lock = $database->selectOne('SELECT pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0)) AS acquired', [$upload->operationId]);
        if ($lock->acquired !== true) {
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.attachment_upload_busy', 'Attachment upload is busy.', legacyCode: 'attachment_upload_busy');
        }

        $message = $database->table('messenger.chatom_msg_messages as message')
            ->join('messenger.msg_channel_scopes as scope', 'scope.chatom_channel_id', '=', 'message.channel_id')
            ->where('message.id', $upload->messageId)->where('message.channel_id', $upload->channelId)
            ->where('message.sender_type', 'user')->where('message.sender_id', $actor)
            ->whereNull('message.deleted_at')->where('message.status', '<>', 'hidden')
            ->whereRaw(self::HISTORY_VISIBLE);
        if (!$message->exists()) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.attachment_access_denied', 'Attachment access denied.', legacyCode: 'attachment_access_denied');
        }

        $intent = $this->intents()->where('id', $upload->operationId);
        $existing = $intent->first();
        $proof = [
            'actor_id' => $actor, 'company_id' => $company, 'channel_id' => $upload->channelId,
            'message_id' => $upload->messageId, 'size_bytes' => $file['size'], 'sha256' => $file['sha256'],
            'mime' => $file['mime'], 'is_voice' => $upload->voice,
        ];
        if ($existing !== null) {
            foreach ($proof as $column => $value) {
                if (($column === 'size_bytes' ? (int) $existing->{$column} : $existing->{$column}) !== $value) {
                    throw new DomainProblem(ProblemCategory::Conflict, 'messenger.attachment_upload_id_conflict', 'Attachment upload operation ID conflict.', legacyCode: 'attachment_upload_id_conflict');
                }
            }

            if (in_array($existing->state, ['clean', 'quarantined'], true)) {
                return ['state' => $existing->state, 'lease' => null, 'pointer' => $existing->pointer];
            }

            if ($existing->state === 'submitting') {
                $expired = $intent->where('lease_expires_at', '<=', $database->raw('clock_timestamp()'))
                    ->update(['state' => 'uncertain', 'lease_token' => null, 'lease_expires_at' => null]);
                if ($expired !== 1) {
                    throw new DomainProblem(ProblemCategory::Conflict, 'messenger.attachment_upload_busy', 'Attachment upload is busy.', legacyCode: 'attachment_upload_busy');
                }
            }
        }

        $lease = (string) Str::uuid7();
        $leaseAttributes = [
            'state' => 'submitting',
            'lease_token' => $lease,
            'lease_expires_at' => $database->raw("clock_timestamp() + interval '120 seconds'"),
        ];
        if ($existing === null) {
            if ($this->intents()->insertOrIgnore(['id' => $upload->operationId, ...$proof, ...$leaseAttributes]) !== 1) {
                throw new DomainProblem(ProblemCategory::Conflict, 'messenger.attachment_upload_id_conflict', 'Attachment upload operation ID conflict.', legacyCode: 'attachment_upload_id_conflict');
            }
        } else {
            $this->intents()->where('id', $upload->operationId)->update($leaseAttributes);
        }

        return ['state' => 'submitting', 'lease' => $lease, 'pointer' => null];
    }

    public function finish(string $id, string $lease, VaulterPointer $pointer, string $definitions, bool $clean): void
    {
        $database = $this->database->connection('pgsql');
        $leaseQuery = $this->intents()->where('id', $id)->where('state', 'submitting')->where('lease_token', $lease)
            ->where('lease_expires_at', '>', $database->raw('clock_timestamp()'));
        $intent = $leaseQuery->first();
        if ($intent === null || !hash_equals($intent->sha256, $pointer->blobRef)) {
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.attachment_upload_fence_lost', 'Attachment upload lease fence lost.', legacyCode: 'attachment_upload_fence_lost');
        }

        if ($leaseQuery->update([
            'state' => $clean ? 'clean' : 'quarantined',
            'pointer' => $pointer->value(),
            'scan_definitions' => $definitions,
            'lease_token' => null,
            'lease_expires_at' => null,
        ]) !== 1) {
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.attachment_upload_fence_lost', 'Attachment upload lease fence lost.', legacyCode: 'attachment_upload_fence_lost');
        }

        if (!$clean) {
            $database->table('messenger.chatom_msg_audit_records')->insert([
                'id' => (string) Str::uuid7(),
                'action' => 'attachment.quarantine',
                'actor_type' => 'user',
                'actor_id' => $intent->actor_id,
                'target' => json_encode(['attachment_id' => $id], JSON_THROW_ON_ERROR),
                'outcome' => 'denied',
                'correlation_id' => $id,
                'occurred_at' => now(),
            ]);

            return;
        }

        $messageIsActive = $database->table('messenger.chatom_msg_messages as message')->where('message.id', $intent->message_id)
            ->where('message.channel_id', $intent->channel_id)->whereNull('message.deleted_at')->where('message.status', '<>', 'hidden')
            ->whereRaw(self::HISTORY_VISIBLE)->exists();
        if (!$messageIsActive) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.attachment_access_denied', 'Attachment access denied.', legacyCode: 'attachment_access_denied');
        }

        $database->table('messenger.chatom_msg_attachments')->insert([
            'id' => $id,
            'message_id' => $intent->message_id,
            'channel_id' => $intent->channel_id,
            'actor_type' => 'user',
            'actor_id' => $intent->actor_id,
            'type' => $intent->is_voice ? 'voice' : 'file',
            'size_bytes' => $intent->size_bytes,
            'state' => 'finalized',
            'url' => $pointer->value(),
            'storage_driver' => 'vaulter_pointer',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function markUncertain(string $id, string $lease): void
    {
        $this->intents()->where('id', $id)->where('state', 'submitting')->where('lease_token', $lease)
            ->update(['state' => 'uncertain', 'lease_token' => null, 'lease_expires_at' => null]);
    }

    public function cleanAttachment(string $id): ?array
    {
        $row = $this->cleanAttachments()->where('intent.id', $id)->first(['intent.channel_id', 'intent.pointer']);

        return $row === null ? null : ['channel_id' => $row->channel_id, 'pointer' => $row->pointer];
    }

    public function forMessages(string $channelId, array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }

        $attachments = [];
        $rows = $this->cleanAttachments()
            ->where('intent.channel_id', $channelId)->whereIn('message.id', $messageIds)
            ->orderBy('intent.id')->get(['intent.id', 'message.id as message_id', 'attachment.type', 'intent.size_bytes', 'intent.waveform']);
        foreach ($rows as $row) {
            $attachments[$row->message_id][] = [
                'id' => $row->id,
                'type' => $row->type,
                'size_bytes' => (int) $row->size_bytes,
                'waveform' => $row->waveform === null ? null : json_decode($row->waveform, true, 4, JSON_THROW_ON_ERROR),
            ];
        }

        return $attachments;
    }

    private function cleanAttachments(): Builder
    {
        return $this->database->connection('pgsql')->table(self::INTENTS.' as intent')
            ->join('messenger.chatom_msg_attachments as attachment', 'attachment.id', '=', 'intent.id')
            ->join('messenger.chatom_msg_messages as message', 'message.id', '=', 'attachment.message_id')
            ->join('messenger.msg_channel_scopes as scope', 'scope.chatom_channel_id', '=', 'attachment.channel_id')
            ->where('intent.state', 'clean')->where('attachment.state', 'finalized')
            ->where(function (Builder $query): void {
                $query->where('intent.is_voice', false)->orWhereNotNull('intent.waveform');
            })
            ->where('attachment.storage_driver', 'vaulter_pointer')
            ->whereColumn('attachment.url', 'intent.pointer')
            ->whereColumn('attachment.channel_id', 'intent.channel_id')
            ->whereColumn('attachment.message_id', 'intent.message_id')
            ->whereColumn('message.channel_id', 'intent.channel_id')->whereNull('message.deleted_at')->where('message.status', '<>', 'hidden')
            ->whereRaw(self::HISTORY_VISIBLE);
    }

    public function pendingVoice(string $id): ?string
    {
        return $this->intents()->where('id', $id)->where('state', 'clean')->where('is_voice', true)
            ->whereNull('waveform')->where('voice_validation_failed', false)->value('pointer');
    }

    public function saveWaveform(string $id, array $peaks): void
    {
        $this->intents()->where('id', $id)->where('state', 'clean')->where('is_voice', true)->whereNull('waveform')->where('voice_validation_failed', false)
            ->update(['waveform' => json_encode($peaks, JSON_THROW_ON_ERROR)]);
    }

    public function rejectVoice(string $id): void
    {
        $this->intents()->where('id', $id)->where('state', 'clean')->where('is_voice', true)->whereNull('waveform')
            ->update(['voice_validation_failed' => true]);
    }

    private function intents(): Builder
    {
        return $this->database->connection('pgsql')->table(self::INTENTS);
    }
}
