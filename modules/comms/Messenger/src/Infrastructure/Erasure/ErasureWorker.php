<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Erasure;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Messenger\Application\Erasure\Services\SubjectErasureOrchestrator;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\Repositories\PgErasureJobs;

final readonly class ErasureWorker
{
    /** @param Closure(ScopeContext): string $serviceActor */
    public function __construct(private PgErasureJobs $jobs, private SubjectErasureOrchestrator $orchestrator,
        private Closure $serviceActor) {}

    public function handle(ScopeContext $worker): void
    {
        foreach ($this->jobs->due($worker) as $row) {
            $scope = new ScopeContext('flexcrm', $worker->accountId, $worker->incarnation, $row->company_id,
                ScopeMode::System, [], $row->requested_by, null, $worker->searchPath, scopeGucNoun: 'company', binding: $worker->binding,
                statementTimeoutMs: 2000);
            try {
                if ($row->requested_by === null) {
                    $scope = new ScopeContext('flexcrm', $scope->accountId, $scope->incarnation, $row->company_id,
                        ScopeMode::System, [], ($this->serviceActor)($scope), null, $worker->searchPath, scopeGucNoun: 'company',
                        binding: $worker->binding, statementTimeoutMs: 2000);
                }
                $this->orchestrator->advance($scope, $row->id);
            } catch (MessengerProblem $problem) {
                if (!in_array($problem->status, [409, 503], true)) {
                    throw $problem;
                }
            }
        }
    }
}
