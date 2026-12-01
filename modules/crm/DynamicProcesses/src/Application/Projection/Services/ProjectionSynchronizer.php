<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Projection\Services;

use FlexCrm\Modules\DynamicProcesses\Application\Projection\Ports\ProjectionRepository;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class ProjectionSynchronizer
{
    public function __construct(private ProjectionRepository $repository) {}

    public function synchronize(ConnectionInterface $db, string $company, string $schema, stdClass $record): void
    {
        $this->repository->synchronizeRecord($db, $company, $schema, $record);
    }

    public function clear(ConnectionInterface $db, string $company, string $id): void
    {
        $this->repository->clearRecord($db, $company, $id);
    }
}
