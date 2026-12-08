<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Erasure;

use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\{MessageId, PurgeMessage};
use Chatom\Spaces\Data\SpaceId;
use Closure;
use FlexChassis\Kernel\Database\{ExternalIoGuard, StateMachineSqlGuard, TenantSqlTransaction};
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\StateMachine\{StateMachine, TransitionGraph};
use FlexCrm\Modules\Messenger\Domain\VaulterPointer;
use FlexCrm\Modules\Notifications\Contracts\RealtimeBroker;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use LogicException;
use Ramsey\Uuid\Uuid;

/**
 * Idempotent Messenger & Notifications subject erasure handler invoked via signed Wire RPC.
 */
final readonly class MessengerSubjectErasureHandler
{
    public const string DELETED_USER = '00000000-0000-7000-8000-000000000001';

    private const string EXECUTIONS = 'messenger.msg_erasure_executions';

    private StateMachineSqlGuard $stateGuard;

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

    /** @var list<array{0: string, 1: string, 2: string}> */
    private const array DERIVED = [
        ['messenger.msg_member_watermarks', 'user_id', 'id'],
        ['messenger.msg_thread_subscriptions', 'user_id', 'id'],
        ['messenger.msg_entity_subscriptions', 'user_id', 'id'],
        ['messenger.msg_search_index', 'sender_id', 'message_id'],
        ['messenger.msg_realtime_publish_intents', 'recipient_id', 'id'],
        ['notifications.ntf_notifications', 'recipient_id', 'id'],
        ['notifications.ntf_preferences', 'user_id', 'user_id, category'],
        ['notifications.ntf_realtime_delivery_intents', 'recipient_id', 'id'],
        ['notifications.ntf_group_members_ref', 'user_id', 'company_id, group_id, user_id'],
    ];

    /**
     * @param Closure(string, string, string): list<string> $revokeSessions
     */
    public function __construct(
        private ConnectionInterface $db,
        private Messages $messages,
        private RealtimeBroker $realtime,
        private Closure $revokeSessions,
        private int $batchSize = 500,
        ?StateMachineSqlGuard $stateGuard = null,
    ) {
        $this->stateGuard = $stateGuard ?? new StateMachineSqlGuard();
    }

    /**
     * @param array<array-key, mixed> $heldArtifacts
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
        // A nested transaction would leave the erasure intent uncommitted during session revocation.
        ExternalIoGuard::assertOutsideTransaction($this->db, 'messenger.subject_erasure');

        if (!Uuid::isValid($erasureJobId) || !Uuid::isValid($subjectId)
            || strtolower($subjectId) === self::DELETED_USER
            || !in_array($subjectType, ['user', 'external_contact'], true)
            || !in_array($erasureMode, ['anonymize_business_context', 'full_purge'], true)) {
            throw new \InvalidArgumentException('Invalid Messenger subject erasure request.');
        }

        $erasureJobId = strtolower($erasureJobId);
        $subjectId = strtolower($subjectId);
        $heldNodeIds = self::heldNodeIds($heldArtifacts);
        $erasureScope = $this->erasureScope($scope, $erasureJobId);
        $subjectKey = hash('sha256', $subjectId.':'.$subjectType);
        $execution = $this->execution($scope, $erasureJobId);

        $existing = TenantSqlTransaction::run($this->db, $erasureScope, function () use (
            $scope,
            $execution,
            $erasureJobId,
            $erasureMode,
            $subjectKey,
        ): array {
            $lock = $this->db->selectOne(
                'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0)) AS acquired',
                ["messenger.erasure:{$scope->accountId}:{$scope->scopeId}:{$erasureJobId}"],
            );
            if ($lock->acquired !== true) {
                throw new LogicException('Messenger erasure execution is busy.');
            }

            $row = (clone $execution)->lock('FOR UPDATE NOWAIT')->first();
            if ($row === null) {
                $checkpoint = ['subject_key' => $subjectKey];
                $execution->insert([
                    'account_id' => $scope->accountId,
                    'company_id' => $scope->scopeId,
                    'erasure_job_id' => $erasureJobId,
                    'erasure_mode' => $erasureMode,
                    'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR),
                ]);

                return ['status' => 'running', 'checkpoint' => $checkpoint];
            }

            $checkpoint = $this->checkpoint($row, $subjectKey, $erasureMode);
            return ['status' => $this->status($row, $checkpoint), 'checkpoint' => $checkpoint];
        });

        if (in_array($existing['status'], ['completed', 'failed'], true)
            || ($existing['status'] === 'accepted' && !$filesTerminal)) {
            return $this->receipt($erasureJobId, (int) ($existing['checkpoint']['redacted_count'] ?? 0),
                replayed: true, status: $existing['status']);
        }

        if ($existing['status'] === 'running' && $subjectType === 'user') {
            // The erasure job ID also fences repeated Redis revocations after an interrupted request.
            foreach (($this->revokeSessions)($scope->accountId, $subjectId, $erasureJobId) as $connectionKey) {
                $this->realtime->terminate($connectionKey);
            }
        }

        return TenantSqlTransaction::run($this->db, $erasureScope, function () use (
            $scope,
            $execution,
            $erasureJobId,
            $subjectId,
            $subjectType,
            $subjectKey,
            $erasureMode,
            $heldNodeIds,
            $filesTerminal,
        ): array {
            $row = (clone $execution)->lock('FOR UPDATE NOWAIT')->first();
            if ($row === null) {
                throw new LogicException('Messenger erasure execution disappeared.');
            }

            $checkpoint = $this->checkpoint($row, $subjectKey, $erasureMode);
            $status = $this->status($row, $checkpoint);
            $redacted = (int) ($checkpoint['redacted_count'] ?? 0);
            if (in_array($status, ['completed', 'failed'], true) || ($status === 'accepted' && !$filesTerminal)) {
                return $this->receipt($erasureJobId, $redacted, replayed: true, status: $status);
            }

            $lease = Uuid::uuid7()->toString();
            $claimed = (clone $execution)
                ->whereRaw('(lease_until IS NULL OR lease_until <= pg_catalog.statement_timestamp())')
                ->update([
                    'lease_token' => $lease,
                    'lease_until' => $this->db->raw("pg_catalog.statement_timestamp() + interval '5 minutes'"),
                ]);
            if ($claimed !== 1) {
                throw new LogicException('Messenger erasure execution is already leased.');
            }
            $this->db->selectOne("SELECT pg_catalog.set_config('messenger.erasure_lease', ?, true)", [$lease]);

            // Files owns custody of pointer-backed attachments. Chatom full purge may
            // cascade attachment metadata, so defer it until Files reports a terminal state.
            $deferMessages = $subjectType === 'user' && $erasureMode === 'full_purge' && !$filesTerminal;
            if ($subjectType === 'user' && $filesTerminal) {
                $redacted += $this->purgeAttachments($scope, $subjectId, $heldNodeIds);
            }

            if (!$deferMessages && ($status !== 'accepted' || $erasureMode === 'full_purge')) {
                foreach (self::SPACES as $space) {
                    $redacted += $this->purgeSpaceMessages($scope, $subjectId, $subjectType, $erasureMode, $space);
                }
            }

            if ($status !== 'accepted') {
                foreach (self::SPACES as $space) {
                    foreach (self::CHATOM_DERIVED as $target) {
                        $redacted += $this->purgeChatomDerived($scope, $subjectId, $subjectType, $space, $target);
                    }
                }
                if ($subjectType === 'user') {
                    foreach (self::DERIVED as [$table, $column, $key]) {
                        $redacted += $this->purgeTableRows($table, $column, $key, (string) $scope->scopeId, $subjectId);
                    }
                }
            }

            $status = $subjectType === 'user' && !$filesTerminal ? 'accepted' : 'completed';

            return $this->finish($execution, $row, $checkpoint, $erasureJobId, $subjectId, $redacted, $status);
        });
    }

    /**
     * Execute external_contact erasure inside an already-open WireKernel transaction.
     * External contact erasure performs pure SQL operations (zero Redis/Reverb external I/O).
     *
     * @return array{erasure_job_id: string, status: string, redacted_count: int, spaces_checked: list<string>, replayed: bool}
     */
    public function purgeExternalContactInTransaction(
        ScopeContext $scope,
        string $erasureJobId,
        string $subjectId,
        string $erasureMode,
    ): array {
        if ($this->db->transactionLevel() !== 1) {
            throw new LogicException('Wire transactional erasure requires an active database transaction.');
        }
        if ($scope->scopeId === null
            || !Uuid::isValid($erasureJobId) || !Uuid::isValid($subjectId)
            || strtolower($subjectId) === self::DELETED_USER
            || !in_array($erasureMode, ['anonymize_business_context', 'full_purge'], true)) {
            throw new \InvalidArgumentException('Invalid Messenger external_contact erasure request.');
        }

        $erasureJobId = strtolower($erasureJobId);
        $subjectId = strtolower($subjectId);
        $subjectKey = hash('sha256', $subjectId.':external_contact');
        $execution = $this->execution($scope, $erasureJobId);

        $lock = $this->db->selectOne(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0)) AS acquired',
            ["messenger.erasure:{$scope->accountId}:{$scope->scopeId}:{$erasureJobId}"],
        );
        if ($lock->acquired !== true) {
            throw new LogicException('Messenger erasure execution is busy.');
        }

        $row = (clone $execution)->lock('FOR UPDATE NOWAIT')->first();
        if ($row === null) {
            $checkpoint = ['subject_key' => $subjectKey];
            $execution->insert([
                'account_id' => $scope->accountId,
                'company_id' => $scope->scopeId,
                'erasure_job_id' => $erasureJobId,
                'erasure_mode' => $erasureMode,
                'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR),
            ]);
            $row = (clone $execution)->lock('FOR UPDATE NOWAIT')->first();
            if ($row === null) {
                throw new LogicException('Messenger erasure execution disappeared.');
            }
        }

        $checkpoint = $this->checkpoint($row, $subjectKey, $erasureMode);
        $status = $this->status($row, $checkpoint);
        $redacted = (int) ($checkpoint['redacted_count'] ?? 0);
        if (in_array($status, ['completed', 'failed'], true)) {
            return $this->receipt($erasureJobId, $redacted, replayed: true, status: $status);
        }

        $lease = Uuid::uuid7()->toString();
        $claimed = (clone $execution)
            ->whereRaw('(lease_until IS NULL OR lease_until <= pg_catalog.statement_timestamp())')
            ->update([
                'lease_token' => $lease,
                'lease_until' => $this->db->raw("pg_catalog.statement_timestamp() + interval '5 minutes'"),
            ]);
        if ($claimed !== 1) {
            throw new LogicException('Messenger erasure execution is already leased.');
        }
        $this->db->selectOne("SELECT pg_catalog.set_config('messenger.erasure_job', ?, true)", [$erasureJobId]);
        $this->db->selectOne("SELECT pg_catalog.set_config('messenger.erasure_lease', ?, true)", [$lease]);

        foreach (self::SPACES as $space) {
            $redacted += $this->purgeSpaceMessages($scope, $subjectId, 'external_contact', $erasureMode, $space);
        }
        foreach (self::SPACES as $space) {
            foreach (self::CHATOM_DERIVED as $target) {
                $redacted += $this->purgeChatomDerived($scope, $subjectId, 'external_contact', $space, $target);
            }
        }

        return $this->finish($execution, $row, $checkpoint, $erasureJobId, $subjectId, $redacted, 'completed');
    }

    /** @return array{erasure_job_id: string, status: string, redacted_count: int, spaces_checked: list<string>}|null */
    public function getStatusInTransaction(ScopeContext $scope, string $erasureJobId): ?array
    {
        if ($this->db->transactionLevel() !== 1) {
            throw new LogicException('Wire transactional status read requires an active database transaction.');
        }
        if ($scope->scopeId === null || !Uuid::isValid($erasureJobId)) {
            throw new \InvalidArgumentException('Invalid erasure_job_id.');
        }

        $row = $this->execution($scope, strtolower($erasureJobId))->first();
        if ($row === null) {
            return null;
        }

        $checkpoint = $this->checkpoint($row);

        return [
            'erasure_job_id' => (string) $row->erasure_job_id,
            'status' => $this->status($row, $checkpoint),
            'redacted_count' => (int) ($checkpoint['redacted_count'] ?? 0),
            'spaces_checked' => array_column(self::SPACES, 0),
        ];
    }

    /** @return array{erasure_job_id: string, status: string, redacted_count: int}|null */
    public function getStatus(ScopeContext $scope, string $erasureJobId): ?array
    {
        if (!Uuid::isValid($erasureJobId)) {
            throw new \InvalidArgumentException('Invalid erasure_job_id.');
        }

        $row = TenantSqlTransaction::readOnly($this->db, $this->erasureScope($scope, $erasureJobId),
            fn (): ?object => $this->execution($scope, $erasureJobId)->first());

        if ($row === null) {
            return null;
        }

        $checkpoint = $this->checkpoint($row);

        return [
            'erasure_job_id' => (string) $row->erasure_job_id,
            'status' => $this->status($row, $checkpoint),
            'redacted_count' => (int) ($checkpoint['redacted_count'] ?? 0),
        ];
    }

    private function execution(ScopeContext $scope, string $erasureJobId): Builder
    {
        return $this->db->table(self::EXECUTIONS)
            ->where('account_id', $scope->accountId)
            ->where('company_id', $scope->scopeId)
            ->where('erasure_job_id', $erasureJobId);
    }

    /** @return array<string, mixed> */
    private function checkpoint(object $row, ?string $subjectKey = null, ?string $erasureMode = null): array
    {
        $checkpoint = json_decode((string) $row->checkpoint, associative: true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($checkpoint)) {
            throw new LogicException('Invalid Messenger erasure checkpoint.');
        }
        if ($subjectKey !== null && !isset($checkpoint['subject_key'])) {
            throw new LogicException('Messenger cannot replay an erasure job without a subject binding.');
        }
        if (($erasureMode !== null && $row->erasure_mode !== $erasureMode)
            || ($subjectKey !== null && $checkpoint['subject_key'] !== $subjectKey)) {
            throw new LogicException('Messenger erasure job is already bound to another request.');
        }

        return $checkpoint;
    }

    /** @param array<string, mixed> $checkpoint */
    private function status(object $row, array $checkpoint): string
    {
        if ($row->status === 'running' && ($checkpoint['awaiting_files'] ?? false) === true) {
            return 'accepted';
        }

        return (string) $row->status;
    }

    private function erasureScope(ScopeContext $scope, string $erasureJobId): ScopeContext
    {
        if (!$scope->scopeMode->isSystem() || $scope->scopeId === null) {
            throw new LogicException('Messenger erasure requires a system scope.');
        }

        $visible = in_array($scope->scopeId, $scope->visibleScopeIds, true) ? [$scope->scopeId] : [];

        return new ScopeContext(
            'flexcrm',
            $scope->accountId,
            $scope->incarnation,
            $scope->scopeId,
            $scope->scopeMode,
            $visible,
            $scope->actorId,
            $scope->activeRoleId,
            $scope->searchPath,
            ['messenger.erasure_job' => $erasureJobId],
            activeRoleSlug: $scope->activeRoleSlug,
            scopeGucNoun: 'company',
            binding: $scope->binding,
            statementTimeoutMs: $scope->statementTimeoutMs,
        );
    }

    /**
     * @param array<array-key, mixed> $heldArtifacts
     * @return array<string, true>
     */
    private static function heldNodeIds(array $heldArtifacts): array
    {
        if (!array_is_list($heldArtifacts)) {
            throw new \InvalidArgumentException('Expected a list of held artifacts.');
        }

        $nodes = [];
        foreach ($heldArtifacts as $hold) {
            $nodeId = is_array($hold) ? ($hold['node_id'] ?? null) : null;
            if (!is_string($nodeId) || !Uuid::isValid($nodeId)) {
                throw new \InvalidArgumentException('Held artifact requires a valid node ID.');
            }
            $nodes[Uuid::fromString($nodeId)->toString()] = true;
        }

        return $nodes;
    }

    /** @param array<string, true> $heldNodeIds */
    private function purgeAttachments(ScopeContext $scope, string $subjectId, array $heldNodeIds): int
    {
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
                $node = $intent->pointer === null ? null : VaulterPointer::parse($intent->pointer)->nodeId;
                $held = $node !== null && isset($heldNodeIds[$node]);
                if (!$held) {
                    $this->db->table('messenger.chatom_msg_attachments')->where('id', $intent->id)->delete();
                }
                $query = $this->db->table('messenger.msg_attachment_intents')
                    ->where('company_id', $scope->scopeId)
                    ->where('id', $intent->id);
                $changed = $held
                    ? $query->update(['actor_id' => self::DELETED_USER, 'waveform' => null])
                    : $query->delete();
                if ($changed !== 1) {
                    throw new LogicException('Messenger could not erase the attachment intent.');
                }
                $total += $changed;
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
                    $this->messages->purge(new PurgeMessage(MessageId::from((string) $id), SpaceId::from($name)));
                    if ($this->db->table($table)->where('id', $id)->exists()) {
                        throw new LogicException('Chatom did not purge the message.');
                    }
                    ++$total;
                } else {
                    $updated = $this->db->table($table)->where('id', $id)->update([
                        'sender_type' => 'user',
                        'sender_id' => self::DELETED_USER,
                    ]);
                    if ($updated !== 1) {
                        throw new LogicException('Messenger could not anonymize the message.');
                    }
                    $total += $updated;
                }
            }
        } while ($ids->count() === $this->batchSize);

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

    private function purgeTableRows(string $table, string $column, string $key, string $companyId, string $subjectId): int
    {
        $total = 0;
        do {
            $deleted = $this->db->delete(
                "DELETE FROM {$table} WHERE company_id = ? AND ({$key}) IN (
                    SELECT {$key} FROM {$table} WHERE company_id = ? AND {$column} = ? LIMIT ?
                )",
                [$companyId, $companyId, $subjectId, $this->batchSize],
            );
            $total += $deleted;
        } while ($deleted === $this->batchSize);

        return $total;
    }

    /**
     * @param array<string, mixed> $checkpoint
     * @return array{erasure_job_id: string, status: string, redacted_count: int, spaces_checked: list<string>, replayed: bool}
     */
    private function finish(
        Builder $execution,
        object $row,
        array $checkpoint,
        string $erasureJobId,
        string $subjectId,
        int $redacted,
        string $status,
    ): array {
        $checkpoint['redacted_count'] = $redacted;
        $checkpoint['awaiting_files'] = $status === 'accepted';
        if ($status === 'completed') {
            $checkpoint['receipt_sha256'] = hash('sha256', $erasureJobId.':'.$subjectId.':'.$redacted);
        }
        $query = (clone $execution)->whereRaw('lease_until > pg_catalog.statement_timestamp()');
        $changes = [
            'spaces_checked' => '{'.implode(',', array_column(self::SPACES, 0)).'}',
            'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR),
            'lease_token' => null,
            'lease_until' => null,
            'updated_at' => $this->db->raw('statement_timestamp()'),
        ];
        if ($status === 'completed') {
            $machine = new StateMachine(
                graph: TransitionGraph::fromArray(['running' => ['completed']]),
                sqlGuard: $this->stateGuard,
                allowedTablesOrConnection: [self::EXECUTIONS],
                connectionOrStateReader: $this->db,
                stateReaderOrGucName: static fn (object $execution): string => (string) $execution->status,
                gucName: 'flexcrm.fsm_guard_token',
            );
            $updated = $machine->fire($row, 'completed', fn (object $execution, string $target): int =>
                $query->update($changes + ['status' => $target]));
        } else {
            $updated = $query->update($changes);
        }
        if ($updated !== 1) {
            throw new LogicException('Messenger erasure execution lease expired.');
        }

        return $this->receipt($erasureJobId, $redacted, replayed: false, status: $status);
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
