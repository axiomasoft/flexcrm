<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Schema\Actions;

use FlexCrm\Modules\SmartProcesses\Application\Projection\Ports\ProjectionRepository;
use FlexCrm\Modules\SmartProcesses\Application\Schema\Services\FieldSchema;
use FlexCrm\Modules\SmartProcesses\Application\Wakeups\Services\IndexBackfillSchedule;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final readonly class SetFieldIndexAction
{
    public function __construct(
        private ProjectionRepository $repository,
        private FieldSchema $schema,
        private IndexBackfillSchedule $wakeup,
    ) {}

    /** Caller authorizes schema management at Tx0. */
    public function execute(ConnectionInterface $db, string $company, string $schema, string $key, bool $enabled, bool $unique, bool $trigram): string
    {
        $this->repository->lockSchema($db, $schema, true);
        $field = $this->repository->fields($db, $company, $schema)[$key] ?? throw SmartProcessesProblems::fromCode('sp_field_not_found', 404);
        $this->schema->definition($field)->withIndex($enabled, $unique, $trigram);
        if ($field->is_indexed === $enabled && $field->is_unique === $unique && $field->is_trgm_indexed === $trigram) {
            return $field->index_state;
        }
        if ($enabled && $field->index_state !== 'none') {
            throw SmartProcessesProblems::fromCode('sp_index_already_exists', 409);
        }
        $generation = (string) Str::uuid7();
        $state = $enabled ? 'backfilling' : 'dropping';
        $this->repository->changeIndex($db, $company, $field->id, [
            'is_indexed' => $enabled, 'is_unique' => $unique, 'is_trgm_indexed' => $trigram,
            'index_state' => $state, 'index_generation' => $generation,
        ]);
        $this->wakeup->schedule($db, $company, $field->id, $generation);

        return $state;
    }
}
