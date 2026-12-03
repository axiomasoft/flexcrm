<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Runtime\Services;

use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Workflows\Application\Approval\ApproverDirectory;
use FlexCrm\Modules\Workflows\Application\Approval\Services\PrepareApprovers;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\Workflows\Contracts\SafeExprEvaluatorPort;
use FlexCrm\Modules\Workflows\Contracts\StageWorkflowFailure;
use FlexCrm\Modules\Workflows\Contracts\StageWorkflowStarter;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowFingerprint;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowProblem;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class DbDagStageWorkflowStarter implements StageWorkflowStarter
{
    public function __construct(
        private WorkflowRepository $workflows,
        private ApproverDirectory $directory,
        private PrepareApprovers $approvers,
        private WorkflowFingerprint $fingerprint,
        private WorkflowExecutionStore $execution,
        private DagEngine $engine,
        private SafeExprEvaluatorPort $expressions,
    ) {}

    /** @return array{0: stdClass, 1: ?string} */
    public function loadPublishedAndDepartment(object $db, object $auth, string $definition): array
    {
        assert($db instanceof ConnectionInterface);
        assert($auth instanceof PreparedAuthorization);

        try {
            return [
                $this->published($db, $auth->companyId, $definition),
                $this->directory->department($db, $auth->companyId, $auth->actorId),
            ];
        } catch (WorkflowProblem $error) {
            throw new StageWorkflowFailure($error->errorCode, $error->status, $error);
        }
    }

    /** @return array{0: string, 1: array, 2: ?string} */
    public function prepareApprovers(object $auth, stdClass $version, ?string $department): array
    {
        assert($auth instanceof PreparedAuthorization);

        try {
            $plans = $this->approvers->forGraph(
                $auth,
                json_decode($version->graph_json, true, flags: JSON_THROW_ON_ERROR),
                $auth->actorId,
                $department,
            );

            return [$version->id, $plans, $department];
        } catch (WorkflowProblem $error) {
            throw new StageWorkflowFailure($error->errorCode, $error->status, $error);
        }
    }

    public function start(object $db, object $auth, string $definition, array $prepared, stdClass $record): ?string
    {
        assert($db instanceof ConnectionInterface);
        assert($auth instanceof PreparedAuthorization);

        try {
            [$expectedVersion, $plans, $department] = $prepared;
            $version = $this->published($db, $auth->companyId, $definition, true);
            if ($version->id !== $expectedVersion) {
                throw new StageWorkflowFailure('sp_workflow_version_changed', 409);
            }
            $recordData = json_decode($record->data, true, flags: JSON_THROW_ON_ERROR);
            // Keep exact, potentially non-JCS-safe integers out of the signed workflow context.
            $subject = ['stage_id' => $record->stage_id] + self::exactContext($recordData);
            $command = $this->fingerprint->operation(['sp.stage', $auth->companyId, $record->id, $record->stage_id, $record->version]);
            $context = ['subject' => $subject];
            $graph = json_decode($version->graph_json, true, flags: JSON_THROW_ON_ERROR);
            if (isset($graph['filter']) && !$this->expressions->evaluate($graph['filter'], [
                'subject' => ['id' => $record->id, 'type' => 'sp_record'] + $subject,
                'initiator' => ['id' => $auth->actorId, 'department_id' => $department],
                'context' => ['causation_depth' => 0], 'approval' => [],
            ], $graph['expression_schema'])) {
                return null;
            }
            $instance = $this->workflows->insert($db, WorkflowRecord::Instance, $auth->companyId, [
                'definition_id' => $definition, 'version_id' => $version->id, 'engine' => $version->engine,
                'status' => 'running', 'operation_id' => $command, 'input_hash' => $this->fingerprint->digest($context),
                'subject_type' => 'sp_record', 'subject_id' => $record->id, 'initiator_id' => $auth->actorId,
                'initiator_dept_id' => $department, 'context_json' => $this->fingerprint->encode($context),
            ]);
            $actor = new WorkflowActor($auth->accountId, $auth->companyId, $auth->actorId, $auth->activeRoleId, 'human');
            $run = $this->execution->fromRow($db, $actor, $instance, $plans);
            $this->execution->event($run, 'proc.instance.started', ['definition_id' => $definition]);
            $this->engine->spawn($run, $run->graph->start);
            $this->engine->tick($run);

            return $instance->id;
        } catch (WorkflowProblem $error) {
            throw new StageWorkflowFailure($error->errorCode, $error->status, $error);
        }
    }

    private function published(ConnectionInterface $db, string $company, string $definition, bool $lock = false): stdClass
    {
        $row = $this->workflows->find($db, WorkflowRecord::Definition, $company, ['id' => $definition, 'is_active' => true], $lock);
        if ($row?->current_published_version_id === null) {
            throw new StageWorkflowFailure('sp_workflow_unpublished', 409);
        }
        $version = $this->workflows->find(
            $db,
            WorkflowRecord::Version,
            $company,
            ['id' => $row->current_published_version_id, 'status' => 'published', 'engine' => 'db_dag'],
        );

        return $version ?? throw new StageWorkflowFailure('sp_workflow_unpublished', 409);
    }

    private static function exactContext(array $data): array
    {
        return array_map(static function (mixed $value): mixed {
            if (is_array($value)) {
                return self::exactContext($value);
            }

            return is_int($value) && ($value < -9007199254740991 || $value > 9007199254740991) ? (string) $value : $value;
        }, $data);
    }
}
