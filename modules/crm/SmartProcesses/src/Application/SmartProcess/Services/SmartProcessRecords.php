<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Services;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\SmartProcesses\Application\Projection\Ports\ProjectionRepository;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Ports\SmartProcessEvents;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Ports\SmartProcessRepository;
use FlexCrm\Modules\SmartProcesses\Contracts\CustomFieldValidator;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use FlexCrm\Modules\Workflows\Contracts\FieldPathReader;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class SmartProcessRecords
{
    public const array FIELDS = ['id', 'title', 'stage_id', 'owner_id', 'department_id', 'data', 'version', 'is_locked', 'archived_at'];

    public function __construct(
        private SmartProcessAccess $access,
        private SmartProcessRepository $store,
        private ProjectionRepository $fields,
        private FieldSchema $schema,
        private CustomFieldValidator $validator,
        private SmartProcessEvents $events,
        private StageWorkflow $workflow,
        private FieldPathReader $fieldPaths,
    ) {}

    public function create(string $slug, array $input): array
    {
        [$company, $actor] = $this->access->scopedRead(static fn (ConnectionInterface $db, string $company, string $actor): array => [$company, $actor]);
        $auth = $this->access->prepare("sp.$slug.create", $input, self::FIELDS, ['company_id' => $company, 'owner_id' => $actor]);
        if ($auth->companyId !== $company || $auth->actorId !== $actor) {
            throw SmartProcessesProblems::fromCode('authorization_denied', 403);
        }

        $snapshot = $this->access->run($auth, fn (ConnectionInterface $db): stdClass => $this->initialStage(
            $db, $company, $this->store->entity($db, $company, $slug)->id,
        ));
        $definition = $snapshot->on_enter_proc_def_id;
        $prepared = $definition === null ? null : $this->workflow->prepare($auth, $definition);

        return $this->access->run($auth, function (ConnectionInterface $db) use ($auth, $slug, $input, $snapshot, $definition, $prepared): array {
            $company = $auth->companyId;
            $entity = $this->lockedEntity($db, $company, $slug);
            $initial = $this->initialStage($db, $company, $entity->id);
            if ($initial->id !== $snapshot->id || $initial->on_enter_proc_def_id !== $definition) {
                throw SmartProcessesProblems::fromCode('sp_stage_definition_changed', 409);
            }
            $data = $this->data($db, $company, $entity, $initial, $input['data'] ?? [], true);
            $record = $this->store->insertRecord($db, $company, $entity->id, [
                'stage_id' => $initial->id, 'owner_id' => $auth->actorId, 'title' => $input['title'],
                'data' => json_encode((object) $data, JSON_THROW_ON_ERROR),
            ]);
            if ($definition !== null && $prepared !== null) {
                $instance = $this->workflow->start($db, $auth, $definition, $prepared, $record);
                if ($instance !== null) {
                    $this->store->updateRecord($db, $company, $record->id, ['active_proc_inst_id' => $instance]);
                }
            }
            $this->events->publish($db, $auth, $slug, 'created', $record);

            return $this->project($auth, $record);
        });
    }

    public function get(string $slug, string $id): array
    {
        [$entity, $record] = $this->snapshot($slug, $id, 'view');
        $auth = $this->authorize($slug, 'view', $entity, $record);

        return $this->access->run($auth, function (ConnectionInterface $db) use ($auth, $entity, $record, $slug): array {
            [, $current] = $this->current($db, $auth, $slug, $entity, $record);

            return $this->project($auth, $current);
        });
    }

    public function update(string $slug, string $id, int $version, array $input): array
    {
        [$entity, $record] = $this->snapshot($slug, $id, 'edit');
        $auth = $this->authorize($slug, 'edit', $entity, $record, $input);

        return $this->access->run($auth, function (ConnectionInterface $db) use ($auth, $slug, $entity, $record, $version, $input): array {
            [$definition, $current] = $this->current($db, $auth, $slug, $entity, $record, $version);
            $changes = ['version' => $current->version + 1] + array_intersect_key($input, ['title' => true]);
            if (isset($input['data'])) {
                $stage = $this->store->stages($db, $auth->companyId, $definition->id)[$current->stage_id];
                $data = $this->data($db, $auth->companyId, $definition, $stage, array_replace($this->decode($current), $input['data']));
                $changes['data'] = json_encode((object) $data, JSON_THROW_ON_ERROR);
            }
            $this->store->updateRecord($db, $auth->companyId, $current->id, $changes);
            $current = $this->store->record($db, $auth->companyId, $definition->id, $current->id);
            $this->events->publish($db, $auth, $slug, 'updated', $current);

            return $this->project($auth, $current);
        });
    }

    public function delete(string $slug, string $id, int $version): void
    {
        [$entity, $record] = $this->snapshot($slug, $id, 'delete');
        $auth = $this->authorize($slug, 'delete', $entity, $record, []);
        $this->access->run($auth, function (ConnectionInterface $db) use ($auth, $slug, $entity, $record, $version): void {
            [, $current] = $this->current($db, $auth, $slug, $entity, $record, $version);
            $this->store->archiveRecord($db, $auth->companyId, $current->id, ++$current->version);
            $this->events->publish($db, $auth, $slug, 'deleted', $current);
        });
    }

    public function snapshot(string $slug, string $id, string $operation, ?string $target = null): array
    {
        $auth = $this->access->prepare("sp.$slug.$operation", collection: true);

        return $this->access->run($auth, function (ConnectionInterface $db) use ($auth, $slug, $id, $target): array {
            $entity = $this->store->entity($db, $auth->companyId, $slug);
            $record = $this->store->record($db, $auth->companyId, $entity->id, $id);
            $stages = $target === null ? [] : $this->store->stages($db, $auth->companyId, $entity->id);

            return [$entity, $record, $stages];
        });
    }

    public function authorize(string $slug, string $operation, stdClass $entity, stdClass $record, ?array $input = null, ?string $target = null): PreparedAuthorization
    {
        $facts = [
            'company_id' => $record->company_id, 'owner_id' => $record->owner_id, 'department_id' => $record->department_id,
            'pipeline_id' => $record->entity_def_id, 'stage' => $record->stage_id, 'target_stage' => $target,
        ];
        if ($entity->company_id !== $record->company_id) {
            throw SmartProcessesProblems::fromCode('authorization_denied', 403);
        }
        $fields = array_values(array_unique([...self::FIELDS, ...$this->fieldPaths->inputPaths($this->output($record))]));

        try {
            return $this->access->prepare("sp.$slug.$operation", $input, $fields, $facts);
        } catch (WireError $error) {
            if ($error->errorCode === 'authorization_denied' && $error->httpStatus() === 403) {
                throw SmartProcessesProblems::fromCode('sp_record_not_found', 404);
            }
            throw $error;
        }
    }

    public function current(ConnectionInterface $db, PreparedAuthorization $auth, string $slug, stdClass $entity, stdClass $snapshot, ?int $version = null): array
    {
        $current = $this->lockedEntity($db, $auth->companyId, $slug);
        if ($current->id !== $entity->id || $auth->companyId !== $snapshot->company_id) {
            throw SmartProcessesProblems::fromCode('authorization_denied', 403);
        }
        $record = $this->store->record($db, $auth->companyId, $entity->id, $snapshot->id, $version !== null);
        if ($record->version !== $snapshot->version || ($version !== null && $record->version !== $version)
            || $record->stage_id !== $snapshot->stage_id || $record->owner_id !== $snapshot->owner_id
            || $record->department_id !== $snapshot->department_id) {
            throw SmartProcessesProblems::fromCode('stale_version', 409);
        }
        if ($version !== null && $record->is_locked) {
            throw SmartProcessesProblems::fromCode('sp_record_locked', 409);
        }

        return [$current, $record];
    }

    public function data(ConnectionInterface $db, string $company, stdClass $entity, stdClass $stage, array $data, bool $defaults = false): array
    {
        $fields = $this->schema->definitions($this->fields->fields($db, $company, $entity->field_schema_id));
        $required = json_decode($stage->required_field_keys, true, flags: JSON_THROW_ON_ERROR);

        return $this->validator->validate($data, $fields, $stage->slug, $required, $defaults);
    }

    public function project(PreparedAuthorization $auth, stdClass $record): array
    {
        return $this->access->project($auth, $this->output($record));
    }

    public function decode(stdClass $record): array
    {
        return json_decode($record->data, true, flags: JSON_THROW_ON_ERROR);
    }

    private function lockedEntity(ConnectionInterface $db, string $company, string $slug): stdClass
    {
        $entity = $this->store->entity($db, $company, $slug);
        $this->fields->lockSchema($db, $entity->field_schema_id);

        return $this->store->entity($db, $company, $slug);
    }

    private function initialStage(ConnectionInterface $db, string $company, string $entity): stdClass
    {
        return array_find($this->store->stages($db, $company, $entity), static fn (stdClass $stage): bool => $stage->stage_kind === 'initial')
            ?? throw SmartProcessesProblems::fromCode('sp_initial_stage_required');
    }

    private function output(stdClass $record): array
    {
        return ['data' => $this->decode($record)] + array_intersect_key((array) $record, array_flip(self::FIELDS));
    }
}
