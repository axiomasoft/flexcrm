<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Erasure;

use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\{MessageId, PurgeMessage};
use Chatom\Spaces\Data\SpaceId;
use Closure;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Notifications\Contracts\RealtimePublisherPort;
use Illuminate\Database\ConnectionInterface;
use LogicException;
use Ramsey\Uuid\Uuid;

/**
 * Idempotent Messenger & Notifications subject erasure handler invoked via signed Wire RPC.
 */
final readonly class MessengerSubjectErasureHandler
{
    public const string DELETED_USER = '00000000-0000-7000-8000-000000000001';

    /** @var list<array{0: string, 1: string, 2: string}> */
    private const array SPACES = [
        ['chatom_msg', 'default', 'msg_channel_scopes'],
        ['chatom_ent', 'entity_discussions', 'msg_entity_channels'],
        ['chatom_omni', 'omnichannel', 'msg_omnichannel_bindings'],
    ];

    /** @var list<array{0: string, 1: string, 2: string, 3: bool}> */
    private const array CHATOM_DERIVED = [
        ['mentions', 'actor', 'message_id', false],
        ['reactions', 'actor', 'message_id', false],
        ['pins', 'pinned_by', 'message_id', false],
        ['message_hides', 'actor', 'message_id', false],
        ['receipts', 'actor', 'resource_id', true],
    ];

    /** @var list<array{0: string, 1: string}> */
    private const array DERIVED = [
        ['messenger.msg_member_watermarks', 'user_id'],
        ['messenger.msg_thread_subscriptions', 'user_id'],
        ['messenger.msg_entity_subscriptions', 'user_id'],
        ['messenger.msg_search_index', 'sender_id'],
        ['messenger.msg_realtime_publish_intents', 'recipient_id'],
        ['notifications.ntf_notifications', 'recipient_id'],
        ['notifications.ntf_preferences', 'user_id'],
        ['notifications.ntf_realtime_delivery_intents', 'recipient_id'],
        ['notifications.ntf_group_members_ref', 'user_id'],
    ];

    /**
     * @param Closure(string, string, string): list<string> $revokeSessions
     */
    public function __construct(
        private ConnectionInterface $db,
        private Messages $messages,
        private RealtimePublisherPort $realtime,
        private Closure $revokeSessions,
        private int $batchSize = 500,
    ) {}

    /**
     * @param list<array<string, mixed>> $heldArtifacts
     * @return array{erasure_job_id: string, status: string, redacted_count: int, spaces_checked: list<string>, replayed: bool}
     */
    public function purgeSubject(
        ScopeContext $scope,
        string $erasureJobId,
        string $subjectId,
        string $subjectType,
        string $erasureMode,
        array $heldArtifacts = [],
        bool $filesTerminal = false,
    ): array {
        if (!Uuid::isValid($erasureJobId) || !Uuid::isValid($subjectId)
            || !in_array($subjectType, ['user', 'external_contact'], true)
            || !in_array($erasureMode, ['anonymize_business_context', 'full_purge'], true)) {
            throw new \InvalidArgumentException('Invalid Messenger subject erasure request.');
        }

        $erasureScope = $this->erasureScope($scope, $erasureJobId);
        $existing = TenantSqlTransaction::readOnly($this->db, $erasureScope, fn (): ?object => $this->db
            ->table('messenger.msg_erasure_executions')
            ->where('erasure_job_id', $erasureJobId)
            ->first(['erasure_job_id', 'status', 'redacted_count']));

        if ($existing !== null && $existing->status === 'completed') {
            return $this->receipt($erasureJobId, (int) $existing->redacted_count, replayed: true);
        }
        if ($existing !== null && $existing->status === 'accepted' && ($subjectType !== 'user' || !$filesTerminal)) {
            return $this->receipt($erasureJobId, (int) $existing->redacted_count, replayed: true, status: 'accepted');
        }

        if ($existing === null) {
            // Revoke Redis sessions and close active Reverb WS connections outside DB transactions (S04).
            foreach (($this->revokeSessions)($scope->accountId, $subjectId, $erasureJobId) as $connectionKey) {
                $this->realtime->terminate($connectionKey);
            }
        }

        return TenantSqlTransaction::run($this->db, $erasureScope, function () use (
            $scope,
            $erasureJobId,
            $subjectId,
            $subjectType,
            $erasureMode,
            $heldArtifacts,
            $filesTerminal,
        ): array {
            $this->db->affectingStatement(
                "INSERT INTO messenger.msg_erasure_executions
                    (account_id, company_id, erasure_job_id, subject_id, subject_type, erasure_mode, status)
                 VALUES (?, ?, ?, ?, ?, ?, 'running')
                 ON CONFLICT (erasure_job_id) DO NOTHING",
                [$scope->accountId, $scope->scopeId, $erasureJobId, $subjectId, $subjectType, $erasureMode],
            );

            $row = $this->db->table('messenger.msg_erasure_executions')
                ->where('erasure_job_id', $erasureJobId)
                ->lock('FOR UPDATE')
                ->first(['erasure_job_id', 'status', 'redacted_count']);

            if ($row !== null && $row->status === 'completed') {
                return $this->receipt($erasureJobId, (int) $row->redacted_count, replayed: true);
            }

            if ($row !== null && $row->status === 'accepted') {
                $redacted = (int) $row->redacted_count;
                if ($subjectType === 'user' && !$filesTerminal) {
                    return $this->receipt($erasureJobId, $redacted, replayed: true, status: 'accepted');
                }
                if ($subjectType === 'user') {
                    $redacted += $this->purgeAttachments($scope, $subjectId, $heldArtifacts);
                }

                return $this->completeExecution($erasureJobId, $subjectId, $redacted);
            }

            $redacted = 0;
            foreach (self::SPACES as $space) {
                $redacted += $this->purgeSpaceMessages($scope, $subjectId, $subjectType, $erasureMode, $space);
                foreach (self::CHATOM_DERIVED as $target) {
                    $redacted += $this->purgeChatomDerived($scope, $subjectId, $subjectType, $space, $target);
                }
            }
            if ($subjectType === 'user') {
                foreach (self::DERIVED as [$table, $column]) {
                    $redacted += $this->purgeTableRows($table, $column, (string) $scope->scopeId, $subjectId);
                }
                if (!$filesTerminal) {
                    $this->db->table('messenger.msg_erasure_executions')
                        ->where('erasure_job_id', $erasureJobId)
                        ->update([
                            'status' => 'accepted',
                            'redacted_count' => $redacted,
                        ]);

                    return $this->receipt($erasureJobId, $redacted, replayed: false, status: 'accepted');
                }
                $redacted += $this->purgeAttachments($scope, $subjectId, $heldArtifacts);
            }

            return $this->completeExecution($erasureJobId, $subjectId, $redacted);
        });
    }

    /** @return array{erasure_job_id: string, status: string, redacted_count: int}|null */
    public function getStatus(ScopeContext $scope, string $erasureJobId): ?array
    {
        if (!Uuid::isValid($erasureJobId)) {
            throw new \InvalidArgumentException('Invalid erasure_job_id.');
        }

        $row = TenantSqlTransaction::readOnly($this->db, $this->erasureScope($scope, $erasureJobId), fn (): ?object => $this->db
            ->table('messenger.msg_erasure_executions')
            ->where('erasure_job_id', $erasureJobId)
            ->first(['erasure_job_id', 'status', 'redacted_count']));

        if ($row === null) {
            return null;
        }

        return [
            'erasure_job_id' => (string) $row->erasure_job_id,
            'status' => (string) $row->status,
            'redacted_count' => (int) $row->redacted_count,
        ];
    }

    private function erasureScope(ScopeContext $scope, string $erasureJobId): ScopeContext
    {
        if (!$scope->scopeMode->isSystem()) {
            throw new LogicException('Messenger erasure requires a system scope.');
        }

        return new ScopeContext(
            'flexcrm',
            $scope->accountId,
            $scope->incarnation,
            $scope->scopeId,
            $scope->scopeMode,
            [],
            $scope->actorId,
            null,
            $scope->searchPath,
            ['messenger.erasure_job' => $erasureJobId],
            scopeGucNoun: 'company',
            binding: $scope->binding,
            statementTimeoutMs: $scope->statementTimeoutMs,
        );
    }

    /** @param list<array<string, mixed>> $heldArtifacts */
    private function purgeAttachments(ScopeContext $scope, string $subjectId, array $heldArtifacts): int
    {
        $holds = array_column($heldArtifacts, 'node_id');
        $total = 0;

        do {
            $intents = $this->db->table('messenger.msg_attachment_intents')
                ->where('company_id', $scope->scopeId)
                ->where('actor_id', $subjectId)
                ->orderBy('id')
                ->limit($this->batchSize)
                ->lock('FOR UPDATE NOWAIT')
                ->get(['id', 'pointer', 'state']);

            foreach ($intents as $intent) {
                if (in_array($intent->state, ['submitting', 'uncertain'], true)) {
                    throw new \RuntimeException('Attachment custody is still unsettled.');
                }
                $node = explode(':', $intent->pointer ?? '')[2] ?? null;
                $this->db->table('messenger.chatom_msg_attachments')->where('id', $intent->id)->delete();
                $query = $this->db->table('messenger.msg_attachment_intents')->where('id', $intent->id);
                if (in_array($node, $holds, true)) {
                    $query->update(['actor_id' => self::DELETED_USER, 'waveform' => null]);
                } else {
                    $query->delete();
                }
                ++$total;
            }
        } while ($intents->count() === $this->batchSize);

        return $total;
    }

    /** @param array{0: string, 1: string, 2: string} $space */
    private function purgeSpaceMessages(
        ScopeContext $scope,
        string $subjectId,
        string $subjectType,
        string $erasureMode,
        array $space,
    ): int {
        [$prefix, $name, $channels] = $space;
        $table = "messenger.{$prefix}_messages";
        $total = 0;

        do {
            $ids = $this->db->table($table.' as m')
                ->join('messenger.'.$channels.' as c', 'c.chatom_channel_id', '=', 'm.channel_id')
                ->where('c.company_id', $scope->scopeId)
                ->where('m.sender_type', $subjectType)
                ->where('m.sender_id', $subjectId)
                ->orderBy('m.id')
                ->limit($this->batchSize)
                ->pluck('m.id');

            foreach ($ids as $id) {
                if ($erasureMode === 'full_purge') {
                    $this->messages->purge(new PurgeMessage(new MessageId((string) $id), new SpaceId($name)));
                } else {
                    $this->db->table($table)->where('id', $id)->update([
                        'sender_type' => 'user',
                        'sender_id' => self::DELETED_USER,
                    ]);
                }
                ++$total;
            }
        } while ($ids->count() === $this->batchSize && $erasureMode === 'full_purge');

        return $total;
    }

    /**
     * @param array{0: string, 1: string, 2: string} $space
     * @param array{0: string, 1: string, 2: string, 3: bool} $target
     */
    private function purgeChatomDerived(
        ScopeContext $scope,
        string $subjectId,
        string $subjectType,
        array $space,
        array $target,
    ): int {
        [$prefix, , $channels] = $space;
        [$suffix, $actor, $message, $receipt] = $target;
        $table = "messenger.{$prefix}_{$suffix}";
        $resource = $receipt ? "AND d.resource_type = 'message'" : '';
        $messageId = $receipt ? 'm.id::text' : 'm.id';
        $total = 0;

        do {
            $deleted = $this->db->delete(<<<SQL
                DELETE FROM {$table} WHERE ctid IN (
                    SELECT d.ctid FROM {$table} d JOIN messenger.{$prefix}_messages m ON {$messageId} = d.{$message}
                    JOIN messenger.{$channels} c ON c.chatom_channel_id = m.channel_id
                    WHERE c.company_id = ? AND d.{$actor}_type = ? AND d.{$actor}_id = ? {$resource}
                    LIMIT ?
                )
                SQL, [$scope->scopeId, $subjectType, $subjectId, $this->batchSize]);
            $total += $deleted;
        } while ($deleted === $this->batchSize);

        return $total;
    }

    private function purgeTableRows(string $table, string $column, string $companyId, string $subjectId): int
    {
        $total = 0;
        do {
            $deleted = $this->db->delete(
                "DELETE FROM {$table} WHERE ctid IN (SELECT ctid FROM {$table} WHERE company_id = ? AND {$column} = ? LIMIT ?)",
                [$companyId, $subjectId, $this->batchSize],
            );
            $total += $deleted;
        } while ($deleted === $this->batchSize);

        return $total;
    }

    /** @return array{erasure_job_id: string, status: string, redacted_count: int, spaces_checked: list<string>, replayed: bool} */
    private function completeExecution(string $erasureJobId, string $subjectId, int $redacted): array
    {
        $hash = hash('sha256', $erasureJobId.':'.$subjectId.':'.$redacted);
        $this->db->table('messenger.msg_erasure_executions')
            ->where('erasure_job_id', $erasureJobId)
            ->update([
                'status' => 'completed',
                'redacted_count' => $redacted,
                'receipt_sha256' => $hash,
                'completed_at' => $this->db->raw('statement_timestamp()'),
            ]);

        return $this->receipt($erasureJobId, $redacted, replayed: false);
    }

    /** @return array{erasure_job_id: string, status: string, redacted_count: int, spaces_checked: list<string>, replayed: bool} */
    private function receipt(string $erasureJobId, int $redactedCount, bool $replayed, string $status = 'completed'): array
    {
        return [
            'erasure_job_id' => $erasureJobId,
            'status' => $status,
            'redacted_count' => $redactedCount,
            'spaces_checked' => array_column(self::SPACES, 0),
            'replayed' => $replayed,
        ];
    }
}
