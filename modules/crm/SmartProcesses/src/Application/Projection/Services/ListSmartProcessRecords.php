<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Projection\Services;

use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\SmartProcesses\Application\Projection\Ports\ProjectionRepository;
use FlexCrm\Modules\SmartProcesses\Application\Projection\Ports\SmartProcessQueryRepository;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Ports\SmartProcessRepository;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Services\SmartProcessAccess;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Services\SmartProcessRecords;
use FlexCrm\Modules\SmartProcesses\Domain\Projection\ProjectionField;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use FlexCrm\Modules\Tasks\Contracts\SavedViewCompiler;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewCursor;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewTarget;
use Illuminate\Database\ConnectionInterface;
use Packman\Data\Laravel\JsonDocuments;
use Packman\Panels\SavedViews\Data\SavedQuery;
use stdClass;

final readonly class ListSmartProcessRecords
{
    public function __construct(
        private SmartProcessAccess $access,
        private SmartProcessRepository $store,
        private ProjectionRepository $fields,
        private SmartProcessRecords $records,
        private SavedViewCompiler $compiler,
        private SmartProcessQueryRepository $queries,
    ) {}

    public function execute(string $slug, SavedQuery $view, ?SavedViewCursor $cursor, int $limit, ?array $search): array
    {
        $permission = "sp.$slug.view";
        $admission = $this->access->prepare($permission, collection: true);
        [$entity, $fields] = $this->access->run($admission, function (ConnectionInterface $db) use ($admission, $slug): array {
            $entity = $this->store->entity($db, $admission->companyId, $slug);

            return [$entity, $this->fields->fields($db, $admission->companyId, $entity->field_schema_id)];
        });
        $paths = SmartProcessRecords::FIELDS;
        foreach ($fields as $key => $field) {
            $paths[] = 'data.'.$key;
            foreach (match ($field->field_type) {
                'money_minor' => ['amount_minor', 'currency'], 'entity_ref' => ['id', 'kind'], default => [],
            } as $child) {
                $paths[] = 'data.'.$key.'.'.$child;
            }
        }
        $auth = $this->access->prepare($permission, schema: $paths, collection: true);
        if ($auth->companyId !== $admission->companyId) {
            throw SmartProcessesProblems::fromCode('authorization_denied', 403);
        }
        $indexed = ProjectionField::readyMappings($fields);
        $trigram = null;
        if ($search !== null) {
            [$key, $term] = $search;
            $path = 'data.'.$key;
            if (!isset($indexed[$path]) || !$fields[$key]->is_trgm_indexed || $auth->fields->hasChildren($path)
                || $auth->fields->mode($path)->rank() < FieldPolicyMode::ReadOnly->rank()) {
                throw SmartProcessesProblems::fromCode('sp_invalid_search_field');
            }
            $trigram = [$indexed[$path]['id'], $term];
        }
        $view = new SavedQuery($view->schemaVersion,
            JsonDocuments::capture(ProjectionField::normalize(JsonDocuments::map($view->filters), $fields)),
            $view->sort, $view->projection, $view->groupBy);
        $target = SavedViewTarget::ProcessRecord;
        $first = $this->compiler->compile($view, $target, $auth, $indexed, $cursor, $limit);
        $second = $first->nextPhase === null ? null : $this->compiler->compile($view, $target, $auth, $indexed, $first->nextPhase, $limit);

        return $this->access->run($auth, function (ConnectionInterface $db) use ($auth, $entity, $slug, $fields, $first, $second, $view, $limit, $trigram): array {
            $this->fields->lockSchema($db, $entity->field_schema_id);
            $current = $this->store->entity($db, $auth->companyId, $slug);
            if ($current->id !== $entity->id || $this->signature($this->fields->fields($db, $auth->companyId, $entity->field_schema_id)) !== $this->signature($fields)) {
                throw SmartProcessesProblems::fromCode('sp_schema_changed', 409);
            }
            $rows = $this->queries->page($db, $auth->companyId, $entity->id, $first, $trigram);
            $phase = $first->phase;
            if ($second !== null && count($rows) < $limit) {
                $tail = array_slice($this->queries->page($db, $auth->companyId, $entity->id, $second, $trigram), 0, $limit - count($rows));
                if ($tail !== []) {
                    $rows = [...$rows, ...$tail];
                    $phase = $second->phase;
                }
            }
            $next = null;
            if (count($rows) === $limit) {
                $last = $rows[array_key_last($rows)];
                $values = [];
                foreach (array_keys($view->sort) as $index) {
                    $value = $last->{'sort_'.$index};
                    $values[] = $value === null ? null : (string) $value;
                }
                $next = ['phase' => $phase, 'id' => $last->id, 'values' => $values];
            }

            return [
                'records' => array_map(fn (stdClass $row): array => $this->records->project($auth, $row), $rows),
                'cursor' => $next,
            ];
        });
    }

    private function signature(array $fields): array
    {
        return array_map(static fn (stdClass $field): array => [$field->id, $field->field_type, $field->index_state, $field->index_generation], $fields);
    }
}
