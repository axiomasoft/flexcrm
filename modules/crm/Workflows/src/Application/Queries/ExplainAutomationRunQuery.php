<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRunRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg\PgAutomationRunRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
use Throwable;

final readonly class ExplainAutomationRunInput
{
    public function __construct(
        #[FromRoute]
        public string $runId,
        #[FromQuery]
        public ?string $minLsn = null,
    ) {}
}

final readonly class ExplainStepLogOutput
{
    public function __construct(
        public int $stepIdx,
        public string $robotCode,
        public string $status,
        public int $durationMs,
        public ?string $errorCode,
        public ?string $errorDetail,
    ) {}
}

final readonly class ExplainAutomationRunOutput
{
    /**
     * @param list<ExplainStepLogOutput> $steps
     */
    public function __construct(
        public string $runId,
        public string $ruleId,
        public string $entityRef,
        public string $status,
        public int $causationDepth,
        public int $aiCreditsReserved,
        public int $aiCreditsConsumed,
        public string $readSource,
        public bool $lsnSynced,
        public array $steps,
    ) {}
}

#[Operation(
    id: 'automation.runs.explain',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Explain an automation run trace using PG 19 WAIT FOR LSN on replica with primary fallback.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/workflows/automation/runs/{runId}/explain')]
#[ExposeWire(path: '/internal/v1/workflows/automation/explain-run', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'automation_explain_run',
    description: 'Explain step-by-step execution trace and anti-loop status for an automation run.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'workflows.automation.view', resourceParam: 'runId')]
#[RequiresEntitlement(featureKey: 'workflows.automation.enabled', appSlot: 'plan:base')]
final readonly class ExplainAutomationRunQuery
{
    public function __construct(
        private AutomationRunRepository $runs,
        private ?ConnectionInterface $replicaDb = null,
        private ?ConnectionInterface $primaryDb = null,
    ) {}

    #[\NoDiscard]
    public function execute(ExplainAutomationRunInput $input, OperationContext $ctx): ExplainAutomationRunOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        $readSource = 'primary';
        $lsnSynced = true;
        $run = null;
        $primaryRepo = $this->primaryDb !== null ? new PgAutomationRunRepository($this->primaryDb) : $this->runs;
        $activeRepo = $primaryRepo;

        if ($this->replicaDb !== null && $input->minLsn !== null && $input->minLsn !== '') {
            $lsnSynced = $this->waitForReplicaLsn($this->replicaDb, $input->minLsn);
            if ($lsnSynced) {
                $replicaRepo = new PgAutomationRunRepository($this->replicaDb);
                $run = $replicaRepo->findById($companyId, $input->runId, $input->minLsn);
                if ($run !== null) {
                    $readSource = 'replica';
                    $activeRepo = $replicaRepo;
                } else {
                    $readSource = 'primary_fallback';
                }
            } else {
                $readSource = 'primary_fallback';
            }
        }

        if ($run === null) {
            $activeRepo = $primaryRepo;
            $run = $primaryRepo->findById($companyId, $input->runId);
        }

        if ($run === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'automation.run_not_found',
                detail: sprintf('Automation run "%s" was not found.', $input->runId),
            );
        }

        $logs = $activeRepo->listStepLogs($companyId, $run->id);
        $steps = array_map(
            static fn ($l): ExplainStepLogOutput => new ExplainStepLogOutput(
                stepIdx: $l->stepIdx,
                robotCode: $l->robotCode,
                status: $l->status->value,
                durationMs: $l->durationMs,
                errorCode: $l->errorCode,
                errorDetail: $l->errorDetail,
            ),
            $logs,
        );

        return new ExplainAutomationRunOutput(
            runId: $run->id,
            ruleId: $run->ruleId,
            entityRef: $run->entityRef,
            status: $run->status->value,
            causationDepth: $run->causationDepth,
            aiCreditsReserved: $run->aiCreditsReserved,
            aiCreditsConsumed: $run->aiCreditsConsumed,
            readSource: $readSource,
            lsnSynced: $lsnSynced,
            steps: $steps,
        );
    }

    private function waitForReplicaLsn(ConnectionInterface $replica, string $lsn): bool
    {
        if (preg_match('/\A[0-9A-Fa-f]+\/[0-9A-Fa-f]+\z/', $lsn) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'automation.invalid_lsn',
                detail: 'minLsn must be a valid PostgreSQL WAL LSN.',
            );
        }

        try {
            $row = $replica->selectOne(
                "WAIT FOR LSN '{$lsn}' WITH (TIMEOUT '1s', NO_THROW)",
                [],
                false,
            );
            $data = $row !== null ? (array) $row : [];
            $status = strtolower((string) ($data['status'] ?? $data['wait_for_lsn'] ?? 'success'));

            return $status !== 'timeout' && $status !== 'timed_out' && $status !== 'not_in_recovery';
        } catch (Throwable) {
            return false;
        }
    }
}
