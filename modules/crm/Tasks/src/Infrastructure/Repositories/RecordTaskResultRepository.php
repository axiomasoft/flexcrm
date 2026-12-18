<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Repositories;

use App\Operations\OperationReceiptStore;
use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Json\{JcsCanonicalizer, JcsDigest};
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

        $db = $this->db->connection();
        $operation = 'tasks.task.'.$action->value;
        $payload = (array) $input;
        if ($input->legacyReason === null) {
            unset($payload['legacyReason']);
        }
        $digest = JcsDigest::ofCanonical($this->jcs->canonicalizeValue($payload))->value;
        try {
            $receipt = $this->receipts->fence($db, $operation, $ctx->idempotencyKey, $digest, $grant->principalId);
        } catch (DomainProblem $error) {
            throw match ($error->errorCode) {
                'protocol.idempotency_payload_mismatch' => TaskRuleViolation::conflict('idempotency_conflict', 'This key belongs to a different request.'),
                'protocol.command_in_progress' => TaskRuleViolation::conflict('command_in_progress', 'Retry the task operation.', true),
                default => $error,
            };
        }
        if ($receipt !== null) {
            return $receipt->payload;
        }

        $body = $fresh();
        $this->receipts->store($db, $operation, $ctx->idempotencyKey, $digest, $grant->principalId, new OperationResultEnvelope(200, $body));

        return $body;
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
            $this->attempts($task)->insert([
                'company_id' => $task->companyId, 'task_id' => $task->id, 'attempt_no' => $number,
                'submitted_by' => $grant->actorId, 'operation_id' => $ctx->operationId->value,
                'result_text' => $input->result['text'] ?? null, 'result_url' => $input->result['url'] ?? null,
            ]);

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

        return $query->orderByDesc('attempt_no')->orderByDesc('id')->limit($limit + 1)
            ->get(['attempt_no', 'decision', 'version', 'result_text', 'result_url', 'reason', 'submitted_at', 'decided_at'])->all();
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
