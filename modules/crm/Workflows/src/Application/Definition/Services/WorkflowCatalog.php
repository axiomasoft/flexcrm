<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Definition\Services;

use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\WorkflowAccess;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\WorkflowFieldPaths;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\Workflows\Domain\Graph\GraphValidator;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowFingerprint;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class WorkflowCatalog
{
    private const array FIELDS = [
        'proc_definitions' => ['id', 'slug', 'kind', 'current_published_version_id', 'is_active', 'source_template_id'],
        'proc_drafts' => ['id', 'definition_id', 'base_version_id', 'revision', 'origin', 'graph_json', 'trigger_config', 'last_validation'],
        'proc_templates' => ['id', 'slug', 'kind', 'source', 'blueprint_json'],
        'proc_incidents' => ['id', 'instance_id', 'step_id', 'error_code', 'status', 'retry_count', 'next_retry_at'],
        'proc_approval_assignments' => ['id', 'approval_step_id', 'weight', 'status', 'version', 'sla_due_at'],
    ];

    public function __construct(private WorkflowAccess $access, private WorkflowRepository $store,
        private FieldPolicyEnforcer $fields, private WorkflowFingerprint $fingerprint) {}

    public function read(Record $record, ?string $id = null, ?string $after = null): array
    {
        $inbox = $record === Record::Assignment;
        $permission = match ($record) {
            Record::Assignment => 'proc.approval.view',
            Record::Incident => 'proc.definition.edit',
            default => 'proc.definition.view',
        };
        $paths = self::FIELDS[$record->value];
        $auth = $this->access->prepare($permission, approvals: $inbox, readFields: WorkflowFieldPaths::catalog($paths));
        $inbox ? $this->access->requireApprovalScope($auth) : $this->access->requireCompanyScope($auth);

        return $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($record, $id, $after, $inbox, $paths, $auth): array {
            $where = $inbox ? ['effective_user_id' => $actor->actorId, 'status' => 'pending'] : [];
            if ($id !== null) {
                $where[$record === Record::Draft ? 'definition_id' : 'id'] = $id;
                $row = $this->store->find($db, $record, $actor->companyId, $where)
                    ?? throw WorkflowsProblems::fromCode('WFL_NOT_FOUND', 404);

                return $this->project($row, $paths, $auth->fields);
            }
            $rows = $this->store->list($db, $record, $actor->companyId, $where, 50, after: $after);

            return array_map(fn (stdClass $row): array => $this->project($row, $paths, $auth->fields), $rows);
        });
    }

    public function save(Record $record, ?string $id, array $input): array
    {
        $allowed = match ($record) {
            Record::Definition => ['slug', 'kind', 'is_active'],
            Record::Template => ['slug', 'kind', 'blueprint'],
            default => [],
        };
        if ($input === [] || array_diff(array_keys($input), $allowed) !== []
            || (isset($input['slug']) && !GraphValidator::identifier($input['slug']))
            || (isset($input['kind']) && !in_array($input['kind'], ['dag_workflow', 'task_approval', 'smart_process'], true))) {
            throw WorkflowsProblems::fromCode('WFL_INVALID_CATALOG_INPUT');
        }
        $auth = $this->access->prepare('proc.definition.edit', $input);
        $this->access->requireCompanyScope($auth);

        return $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($record, $id, $input): array {
            $data = $input;
            if ($record === Record::Template && isset($data['blueprint'])) {
                $data['blueprint_json'] = $this->fingerprint->encode((object) $data['blueprint']);
                unset($data['blueprint']);
            }
            if ($id === null) {
                if (!isset($data['kind'], $data['slug']) || ($record === Record::Template && !isset($data['blueprint_json']))) {
                    throw WorkflowsProblems::fromCode('WFL_INVALID_CATALOG_INPUT');
                }
                $row = $this->store->insert($db, $record, $actor->companyId, $data + ($record === Record::Template ? ['source' => 'manual'] : []));

                return ['id' => $row->id];
            }
            $row = $this->store->find($db, $record, $actor->companyId, ['id' => $id], true)
                ?? throw WorkflowsProblems::fromCode('WFL_NOT_FOUND', 404);
            if (($record === Record::Template && $row->source !== 'manual') || isset($data['kind']) && $data['kind'] !== $row->kind) {
                throw WorkflowsProblems::fromCode('WFL_CATALOG_IMMUTABLE', 409);
            }
            $this->store->update($db, $record, $actor->companyId, $id, $data);

            return ['id' => $id];
        });
    }

    public function delete(Record $record, string $id): void
    {
        if (!in_array($record, [Record::Definition, Record::Template, Record::Draft], true)) {
            throw WorkflowsProblems::fromCode('WFL_INVALID_CATALOG_INPUT');
        }
        $auth = $this->access->prepare('proc.definition.edit', []);
        $this->access->requireCompanyScope($auth);
        $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($record, $id): void {
            if ($record === Record::Draft && $this->store->find($db, Record::Definition, $actor->companyId, ['id' => $id], true) === null) {
                throw WorkflowsProblems::fromCode('WFL_NOT_FOUND', 404);
            }
            $row = $this->store->find($db, $record, $actor->companyId, [$record === Record::Draft ? 'definition_id' : 'id' => $id], true)
                ?? throw WorkflowsProblems::fromCode('WFL_NOT_FOUND', 404);
            if ($record === Record::Template && $row->source !== 'manual') {
                throw WorkflowsProblems::fromCode('WFL_CATALOG_IMMUTABLE', 409);
            }
            $this->store->delete($db, $record, $actor->companyId, $row->id);
        });
    }

    private function project(stdClass $row, array $paths, \FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy $policy): array
    {
        $data = array_intersect_key((array) $row, array_flip($paths));
        foreach (['graph_json', 'trigger_config', 'last_validation', 'blueprint_json'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = json_decode($data[$field], true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $this->fields->projectRead($policy, $data);
    }
}
