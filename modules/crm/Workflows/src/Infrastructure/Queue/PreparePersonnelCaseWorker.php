<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Queue;

use App\Operations\CrmOperationIntentHandler;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\PreparePersonnelCaseRepository;
use Illuminate\Database\ConnectionInterface;

/**
 * Fenced worker for `workflows.personnel.prepare` durable intents.
 *
 * Processes a personnel batch in bounded chunks, creating independent per-employee
 * personnel cases with stable (company_id, batch_id, employee_id) identity and
 * honouring the batch stop fence (`stopped_at IS NOT NULL`).
 */
final readonly class PreparePersonnelCaseWorker implements CrmOperationIntentHandler
{
    public const string KIND = 'workflows.personnel.prepare';

    public function __construct(
        private PreparePersonnelCaseRepository $repository = new PreparePersonnelCaseRepository(),
    ) {}

    public function kind(): string
    {
        return self::KIND;
    }

    public function maxReconciliationAttempts(): int
    {
        return 10;
    }

    public function authorize(ScopeContext $scope, string $actorId, string $subjectId, string $action): void
    {
        if ($scope->scopeId === null || $scope->actorId !== $actorId || $subjectId === '') {
            throw WorkflowsProblems::fromCode('personnel_prepare_denied', 403, 'Personnel batch preparation denied.');
        }
    }

    public function reconcile(array $command, int $deadlineNs): ?array
    {
        if (hrtime(true) >= $deadlineNs) {
            return ['state' => 'uncertain', 'error_code' => 'deadline_exceeded'];
        }

        return null;
    }

    public function submit(array $command, int $deadlineNs): array
    {
        if (hrtime(true) >= $deadlineNs) {
            return ['state' => 'uncertain', 'error_code' => 'deadline_exceeded'];
        }

        return [
            'state' => 'succeeded',
            'result_ref' => (string) ($command['subject_id'] ?? ''),
        ];
    }

    public function project(array $command, array $outcome): void {}

    /**
     * Executes one bounded preparation slice on the tenant database.
     *
     * @param list<string> $employeeIds
     * @param callable(string $employeeId, string $batchId): string $instanceFactory
     * @return array{batchRef: string, prepared: list<array{caseId: string, employeeId: string, instanceId: string}>, skippedExisting: int, stopped: bool}
     */
    public function processBatchSlice(
        ConnectionInterface $db,
        string $companyId,
        string $batchId,
        array $employeeIds,
        callable $instanceFactory,
        int $chunkLimit = 25,
    ): array {
        return $this->repository->prepareBatchChunk(
            db: $db,
            companyId: $companyId,
            batchId: $batchId,
            employeeIds: $employeeIds,
            instanceFactory: $instanceFactory,
            chunkLimit: $chunkLimit,
        );
    }
}
