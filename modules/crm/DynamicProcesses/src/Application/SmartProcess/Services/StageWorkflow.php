<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Services;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\ApproverDirectory;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\Services\PrepareApprovers;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\DagEngine;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\WorkflowExecutionStore;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Contracts\SafeExprEvaluatorPort;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowFingerprint;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord;
use FlexCrm\Modules\DynamicProcesses\Domain\SmartProcess\SmartProcessProblem;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class StageWorkflow
{
    public function __construct(
        private SmartProcessAccess $access,
        private WorkflowRepository $workflows,
        private TariffGatePort $tariff,
        private ApproverDirectory $directory,
        private PrepareApprovers $approvers,
        private WorkflowFingerprint $fingerprint,
        private WorkflowExecutionStore $execution,
        private DagEngine $engine,
        private SafeExprEvaluatorPort $expressions,
    ) {}

    public function prepare(PreparedAuthorization $auth, string $definition): array
    {
        $this->tariff->requireFeature($auth->accountId, 'tasks.dynamic_workflows', true, $auth->policyEpoch);
        [$version, $department] = $this->access->run($auth, fn (ConnectionInterface $db): array => [
            $this->published($db, $auth->companyId, $definition),
            $this->directory->department($db, $auth->companyId, $auth->actorId),
        ]);

        return [$version->id, $this->approvers->forGraph($auth, json_decode($version->graph_json, true, flags: JSON_THROW_ON_ERROR),
            $auth->actorId, $department), $department];
    }

    public function start(ConnectionInterface $db, PreparedAuthorization $auth, string $definition, array $prepared, stdClass $record): ?string
    {
        [$expectedVersion, $plans, $department] = $prepared;
        $version = $this->published($db, $auth->companyId, $definition, true);
        if ($version->id !== $expectedVersion) {
            throw new SmartProcessProblem('sp_workflow_version_changed', 409);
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
    }

    private function published(ConnectionInterface $db, string $company, string $definition, bool $lock = false): stdClass
    {
        $row = $this->workflows->find($db, WorkflowRecord::Definition, $company, ['id' => $definition, 'is_active' => true], $lock);
        if ($row?->current_published_version_id === null) {
            throw new SmartProcessProblem('sp_workflow_unpublished', 409);
        }
        $version = $this->workflows->find($db, WorkflowRecord::Version, $company,
            ['id' => $row->current_published_version_id, 'status' => 'published', 'engine' => 'db_dag']);

        return $version ?? throw new SmartProcessProblem('sp_workflow_unpublished', 409);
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
