<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Repositories;

use App\Operations\OperationReceiptStore;
use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Json\{JcsCanonicalizer, JcsDigest};
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Application\Dtos\RecordTaskResultInput;
use FlexCrm\Modules\Tasks\Domain\Task\{TaskRuleViolation, TaskSnapshot, TaskTransition};
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\Query\Builder;

final readonly class RecordTaskResultRepository
{
    public function __construct(
        private ScopedDatabasePort $db,
        private OperationReceiptStore $receipts,
        private JcsCanonicalizer $jcs,
    ) {}

    public function assertScope(PreparedAuthorization $grant, OperationContext $ctx): void
    {
        $scope = $this->db->scope();
        if ($scope->scopeMode !== ScopeMode::Scoped || $ctx->companyMode !== $scope->scopeMode->value || !$scope->verifyBinding || !$scope->binding
            || $scope->actorId !== $grant->actorId || $scope->accountId !== $grant->accountId
            || $scope->scopeId !== $grant->companyId || $scope->activeRoleId !== $grant->activeRoleId
            || $grant->staleEntitlements || $ctx->accountId->value !== $grant->accountId
            || $ctx->activeCompanyId?->value !== $grant->companyId || $ctx->actorUserId->value !== $grant->actorId
            || $ctx->activeRoleId?->value !== $grant->activeRoleId || $ctx->policyEpoch !== $grant->policyEpoch
            || !in_array($grant->companyId, $ctx->visibleCompanyIds, true)
            || $ctx->operationId->value === '00000000-0000-7000-8000-000000000000') {
            throw TaskRuleViolation::denied('authorization_denied', 'Task authorization changed.');
        }
        if ($ctx->isExpired(hrtime(true))) {
            throw WireDeadlineBudget::exceeded();
        }
    }

    /** @param Closure(): array<string, mixed> $fresh */
    public function once(
        PreparedAuthorization $grant, OperationContext $ctx, RecordTaskResultInput $input,
        TaskTransition $action, Closure $fresh,
    ): array {
        $this->assertScope($grant, $ctx);
        if ($ctx->idempotencyKey === null) {
            return $fresh();
        }

        $receipt = $this->replay($grant, $ctx, $input, $action);
        if ($receipt !== null) {
            return $receipt;
        }
        if ($action === TaskTransition::Submit) {
            $this->fence(AttachResultRevisionRepository::PREPARE, $grant, $ctx,
                JcsDigest::ofCanonical($this->jcs->canonicalizeValue((array) $input))->value,
                AttachResultRevisionRepository::stepKey(AttachResultRevisionRepository::PREPARE, $ctx->idempotencyKey));
        }
        $body = $fresh();
        $this->receipts->store($this->db->connection(), 'tasks.task.'.$action->value, $ctx->idempotencyKey,
            $this->digest($input), $grant->principalId, new OperationResultEnvelope(200, $body));

        return $body;
    }

    private function digest(RecordTaskResultInput $input): string
    {
        $payload = (array) $input;
        if ($input->legacyReason === null) {
            unset($payload['legacyReason']);
        }

        return JcsDigest::ofCanonical($this->jcs->canonicalizeValue($payload))->value;
    }

    private function fence(string $operation, PreparedAuthorization $grant, OperationContext $ctx, string $digest, ?string $stepKey = null): ?array
    {
        try {
            return $this->receipts->fence($this->db->connection(), $operation, $stepKey ?? $ctx->idempotencyKey, $digest, $grant->principalId)?->payload;
        } catch (DomainProblem $error) {
            throw match ($error->errorCode) {
                'protocol.idempotency_payload_mismatch' => TaskRuleViolation::conflict('idempotency_conflict', 'This key belongs to a different request.'),
                'protocol.command_in_progress' => TaskRuleViolation::conflict('command_in_progress', 'Retry the task operation.', true),
                default => $error,
            };
        }
    }

    public function replay(PreparedAuthorization $grant, OperationContext $ctx, RecordTaskResultInput $input, TaskTransition $action): ?array
    {
        $this->assertScope($grant, $ctx);

        return $ctx->idempotencyKey === null ? null : $this->fence('tasks.task.'.$action->value, $grant, $ctx, $this->digest($input));
    }

    private function confirmedFiles(PreparedAuthorization $grant, OperationContext $ctx, RecordTaskResultInput $input): array
    {
        $receipt = $this->fence(AttachResultRevisionRepository::CONFIRM, $grant, $ctx,
            JcsDigest::ofCanonical($this->jcs->canonicalizeValue((array) $input))->value,
            AttachResultRevisionRepository::stepKey(AttachResultRevisionRepository::CONFIRM, $ctx->idempotencyKey));
        if (!is_array($receipt) || !UuidV7::isValid($receipt['operationId'] ?? null)
            || !is_array($receipt['files'] ?? null) || count($receipt['files']) !== count($input->result['files'])) {
            throw TaskRuleViolation::conflict('file_unavailable', 'The retained revision set is unavailable.');
        }
        foreach ($receipt['files'] as $i => $ref) {
            if (($ref['nodeId'] ?? null) !== $input->result['files'][$i]['nodeId']
                || ($ref['revisionId'] ?? null) !== $input->result['files'][$i]['revisionId']
                || !in_array($ref['revisionKind'] ?? null, ['file', 'document'], true)) {
                throw TaskRuleViolation::conflict('file_unavailable', 'The retained revision set is unavailable.');
            }
        }

        return $receipt;
    }

    /** Call under the same task row lock and transaction as the status transition.
     * @return array{attemptNo:int,reviewState:string}|array{}
     */
    public function recordLocked(
        TaskSnapshot $task, RecordTaskResultInput $input, TaskTransition $action,
        PreparedAuthorization $grant, OperationContext $ctx,
    ): array {
        $this->assertScope($grant, $ctx);
        if ($task->companyId !== $grant->companyId || $task->id !== strtolower($input->id) || !$grant->mutation) {
            throw TaskRuleViolation::denied('authorization_denied', 'Task authorization changed.');
        }
        $pending = $this->attempts($task)->where('decision', 'pending');
        $row = (clone $pending)->lock('for update nowait')->first(['id', 'attempt_no', 'version']);

        if ($action === TaskTransition::Submit) {
            if ($row !== null) {
                throw self::stale();
            }
            if ($input->result === null) {
                return [];
            }
            $number = (int) $this->attempts($task)->max('attempt_no') + 1;
            $files = isset($input->result['files']) ? $this->confirmedFiles($grant, $ctx, $input) : null;
            $attemptId = UuidV7::generate();
            $this->attempts($task)->insert([
                'id' => $attemptId, 'company_id' => $task->companyId, 'task_id' => $task->id, 'attempt_no' => $number,
                'submitted_by' => $grant->actorId, 'operation_id' => $files['operationId'] ?? $ctx->operationId->value,
                'result_text' => $input->result['text'] ?? null, 'result_url' => $input->result['url'] ?? null,
            ]);
            foreach ($files['files'] ?? [] as $i => $reference) {
                $this->db->connection()->table('tasks.result_files')->insert([
                    'company_id' => $task->companyId, 'attempt_id' => $attemptId, 'ordinal' => $i + 1,
                    'node_id' => $reference['nodeId'], 'revision_kind' => $reference['revisionKind'], 'revision_id' => $reference['revisionId'],
                ]);
            }

            return ['attemptNo' => $number, 'reviewState' => 'pending'];
        }

        if ($input->attemptNo !== null && $input->attemptNo !== (int) ($row->attempt_no ?? 0)) {
            throw self::stale();
        }
        if ($row === null) {
            return [];
        }
        if ($action->reviewDecision() && ($input->version === null || $ctx->idempotencyKey === null)) {
            throw TaskRuleViolation::invalidInput('A version and key are required to review a result.', 'validation_failed');
        }
        $decision = match ($action) {
            TaskTransition::Reject => 'returned',
            TaskTransition::Accept => 'accepted',
            TaskTransition::Cancel => 'cancelled',
            default => throw self::stale(),
        };
        $now = $this->db->connection()->raw('pg_catalog.clock_timestamp()');
        $updated = $pending->where(['id' => $row->id, 'version' => $row->version])->update([
            'reviewer_id' => $grant->actorId, 'decision' => $decision, 'decided_at' => $now,
            'decision_operation_id' => $ctx->operationId->value, 'reason' => $input->rejectReason,
            'version' => (int) $row->version + 1, 'updated_at' => $now,
        ]);
        if ($updated !== 1) {
            throw self::stale();
        }

        return ['attemptNo' => (int) $row->attempt_no, 'reviewState' => $decision];
    }

    public function summary(TaskSnapshot $task): array
    {
        return ['count' => (int) $this->attempts($task)->count()];
    }

    /** @return list<object> */
    public function history(TaskSnapshot $task, ?int $before, int $limit): array
    {
        $query = $this->attempts($task);
        if ($before !== null) {
            $query->where('attempt_no', '<', $before);
        }

        $rows = $query->orderByDesc('attempt_no')->orderByDesc('id')->limit($limit + 1)
            ->get(['id', 'attempt_no', 'decision', 'version', 'result_text', 'result_url', 'reason', 'submitted_at', 'decided_at'])->all();
        foreach ($rows as $row) {
            $row->files = [];
            if ($row->result_text === null && $row->result_url === null) {
                $references = $this->db->connection()->table('tasks.result_files')
                    ->where(['company_id' => $task->companyId, 'attempt_id' => $row->id])->orderBy('ordinal')
                    ->get(['node_id', 'revision_kind', 'revision_id']);
                foreach ($references as $reference) {
                    $row->files[] = ['nodeId' => $reference->node_id, 'revisionKind' => $reference->revision_kind, 'revisionId' => $reference->revision_id];
                }
            }
        }

        return $rows;
    }

    private function attempts(TaskSnapshot $task): Builder
    {
        return $this->db->connection()->table('tasks.result_attempts')->where(['company_id' => $task->companyId, 'task_id' => $task->id]);
    }

    private static function stale(): TaskRuleViolation
    {
        return TaskRuleViolation::conflict('stale_version', 'The pending result changed. Refresh and retry.');
    }
}
