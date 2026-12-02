<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexCrm\Modules\Audit\Application\Erasure\Services\SubjectErasureOrchestrator;
use FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories\PgErasureJobs;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class ErasureWorker
{
    /** @param Closure(ScopeContext): string $serviceActor */
    public function __construct(
        private PgErasureJobs $jobs,
        private SubjectErasureOrchestrator $orchestrator,
        private Closure $serviceActor,
        private ?DatabaseManager $database = null,
        private ?FencedConsumer $consumer = null,
        private ?KnowKitErasureReceiptConsumer $receiptConsumer = null,
    ) {}

    public function consumeReceipts(string $worker, int $limit = 10): int
    {
        if ($this->database === null || $this->consumer === null || $this->receiptConsumer === null) {
            return 0;
        }

        $db = $this->database->connection('pgsql');
        if (!in_array($db->getConfig('username'), ['feed_worker', 'comms_social_worker'], true)) {
            throw new LogicException('Erasure receipt consumption requires the Feed worker role.');
        }

        return $this->consumer->consumeBatch($db, $this->receiptConsumer, $worker, $limit)->ackedCount;
    }

    public function handle(ScopeContext $worker): void
    {
        $this->consumeReceipts((string) gethostname());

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
            } catch (DomainProblem $problem) {
                if (!in_array($problem->httpStatus(), [409, 503], true)) {
                    throw $problem;
                }
            }
        }
    }
}
