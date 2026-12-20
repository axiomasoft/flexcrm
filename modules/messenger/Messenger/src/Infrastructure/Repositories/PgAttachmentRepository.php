<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository;
use FlexCrm\Modules\Messenger\Domain\AttachmentUpload;
use FlexCrm\Modules\Messenger\Domain\VaulterPointer;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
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

    private const string INTENTS = 'messenger.attachment_intents';

    public function __construct(private DatabaseManager $database, private StateMachineSqlGuard $guard) {}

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
                $expired = $this->transition($intent->where('state', 'submitting')->where('lease_token', $existing->lease_token)
                    ->where('lease_expires_at', '<=', $database->raw('clock_timestamp()')), ['state' => 'uncertain', 'lease_token' => null, 'lease_expires_at' => null]);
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
            if ($this->transition($this->intents()->where('id', $upload->operationId)->where('state', 'uncertain'), $leaseAttributes) !== 1) {
                throw self::busy();
            }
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

        if ($this->transition($leaseQuery->where('sha256', $pointer->blobRef), [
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

    public function markUncertain(string $id, string $lease, ?string $entityChannel = null): void
    {
        if ($entityChannel !== null) {
            $this->entityScope($entityChannel);
        }
        $this->transition($this->intents()->where('id', $id)->where('state', 'submitting')->where('lease_token', $lease)
            ->whereRaw('lease_expires_at > clock_timestamp()'), ['state' => 'uncertain', 'lease_token' => null, 'lease_expires_at' => null]);
    }

    public function cleanAttachment(string $id): ?array
    {
        $row = $this->cleanAttachments()->where('intent.id', $id)->first(['intent.channel_id', 'intent.message_id', 'intent.pointer']);

        return $row === null ? null : ['channel_id' => $row->channel_id, 'message_id' => $row->message_id, 'pointer' => $row->pointer];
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

        foreach ($this->visibleReferences(null)->where('intent.channel_id', $channelId)->whereIn('message.id', $messageIds)
            ->orderBy('intent.id')->get(['intent.id', 'intent.message_id']) as $row) {
            $attachments[$row->message_id][] = self::summary($row->id);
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

    private function transition(Builder $row, array $change): int
    {
        $db = $this->database->connection('pgsql');
        if (!$db->transactionLevel() || $row->getConnection() !== $db || $row->from !== self::INTENTS) {
            throw new \LogicException('A Messenger attachment transaction is required.');
        }

        return $this->guard->runGuarded('messenger.attachment_intent', [self::INTENTS],
            static fn (): int => $row->update($change), $db, gucName: 'flexcrm.fsm_guard_token');
    }

    private static function busy(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Conflict, 'messenger.attachment_upload_busy', 'Attachment is busy.', retryable: true);
    }

    private function entityScope(string $channel): void
    {
        $this->database->connection('pgsql')->selectOne("SELECT pg_catalog.set_config('messenger.entity_attachment_channel', ?, true)", [$channel], false);
    }

    private function requireMessage(array $binding): void
    {
        $entity = $binding['entity_channel_id'];
        if ($entity !== null) {
            $this->entityScope($entity);
        }
        $table = $entity !== null ? 'messenger.chatom_ent_messages' : 'messenger.chatom_msg_messages';
        $query = $this->database->connection('pgsql')->table($table.' as message')
            ->where('message.channel_id', $entity ?? $binding['channel_id'])->where('message.id', $binding['message_id'])
            ->where('message.sender_type', 'user')->where('message.sender_id', $binding['actor_id'])
            ->whereIn('message.status', ['sent', 'delivered', 'read'])->whereNull('message.deleted_at');
        if ($entity === null) {
            $query->whereRaw(self::HISTORY_VISIBLE);
        }
        if ($query->lock('FOR SHARE NOWAIT')->first(['message.id']) === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.attachment_access_denied', 'Attachment access denied.');
        }
    }

    public function claimReference(string $operation, array $binding): ?string
    {
        $this->requireMessage($binding);
        $db = $this->database->connection('pgsql');
        if ($db->scalar('SELECT pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$operation], false) !== true) {
            throw self::busy();
        }
        $current = $this->intents()->where('id', $operation)->lock('FOR UPDATE NOWAIT')->first();
        $conflict = new DomainProblem(ProblemCategory::Conflict, 'messenger.attachment_upload_id_conflict', 'Operation conflict.');
        $lease = (string) Str::uuid7();
        $values = ['state' => 'submitting', 'lease_token' => $lease,
            'lease_expires_at' => $db->raw("clock_timestamp() + interval '120 seconds'")];
        if ($current === null) {
            if ($this->intents()->insertOrIgnore(['id' => $operation, 'is_voice' => false] + $binding + $values) !== 1) {
                throw $conflict;
            }
            return $lease;
        }
        foreach ($binding as $field => $expected) {
            if ($current->{$field} !== $expected) {
                throw $conflict;
            }
        }
        if ($current->state === 'clean') {
            return null;
        }
        if ($current->state === 'submitting') {
            $expired = $this->intents()->where('id', $operation)->where('state', 'submitting')
                ->where('lease_token', $current->lease_token)->whereRaw('lease_expires_at <= clock_timestamp()');
            if ($this->transition($expired, ['state' => 'uncertain', 'lease_token' => null, 'lease_expires_at' => null]) !== 1) {
                throw self::busy();
            }
        }
        if ($this->transition($this->intents()->where('id', $operation)->where('state', 'uncertain'), $values) !== 1) {
            throw self::busy();
        }

        return $lease;
    }

    public function finishReference(string $operation, array $binding, string $lease, array $receipt): void
    {
        $this->requireMessage($binding);
        $row = $this->intents()->where('id', $operation)->where($binding)->where('state', 'submitting')
            ->where('lease_token', $lease)->whereRaw('lease_expires_at > clock_timestamp() AND clock_timestamp() < ?::timestamptz', [$receipt['expiresAt']]);
        if ($this->transition($row, ['state' => 'clean', 'lease_token' => null, 'lease_expires_at' => null,
            'pointer_ref' => $receipt['pointerRef'], 'retention_receipt' => $receipt['receiptRef'] ?? null,
            'revision_kind' => $binding['link_mode'] === 'pin' ? $receipt['revisionKind'] : null]) !== 1) {
            throw self::busy();
        }
    }

    public function reference(string $id, ?string $entityChannel = null, ?string $message = null): ?array
    {
        $query = $this->visibleReferences($entityChannel)->where('intent.id', $id);
        if ($message !== null) {
            $query->where('message.id', $message);
        }
        $row = $query->first(['intent.id', 'intent.channel_id', 'intent.entity_channel_id', 'intent.message_id',
            'intent.node_id', 'intent.link_mode', 'intent.revision_id', 'intent.revision_kind']);

        return $row === null ? null : (array) $row;
    }

    public function entityReferences(string $channel, array $messages): array
    {
        $result = [];
        foreach ($this->visibleReferences($channel)->whereIn('message.id', $messages)->orderBy('intent.id')
            ->get(['intent.id', 'intent.message_id']) as $row) {
            $result[$row->message_id][] = self::summary($row->id);
        }

        return $result;
    }

    private static function summary(string $id): array
    {
        return ['id' => $id, 'type' => 'drive', 'size_bytes' => null, 'waveform' => null];
    }

    private function visibleReferences(?string $entity): Builder
    {
        if ($entity !== null) {
            $this->entityScope($entity);
        }
        $messages = $entity === null ? 'messenger.chatom_msg_messages' : 'messenger.chatom_ent_messages';
        $query = $this->database->connection('pgsql')->table(self::INTENTS.' as intent')
            ->join($messages.' as message', 'message.id', '=', 'intent.message_id')
            ->whereNotNull('intent.node_id')->where('intent.state', 'clean')->whereNotNull('intent.pointer_ref')
            ->whereNull('message.deleted_at')->whereIn('message.status', ['sent', 'delivered', 'read']);

        return $entity === null
            ? $query->whereColumn('message.channel_id', 'intent.channel_id')->whereRaw(self::HISTORY_VISIBLE)
            : $query->where('intent.entity_channel_id', $entity)->where('message.channel_id', $entity);
    }

    private function intents(): Builder
    {
        return $this->database->connection('pgsql')->table(self::INTENTS);
    }
}
