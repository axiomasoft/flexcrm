<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Projection\Ports;

use Illuminate\Database\ConnectionInterface;
use stdClass;

interface ProjectionRepository
{
    public function lockSchema(ConnectionInterface $db, string $schema, bool $exclusive = false): void;

    public function fields(ConnectionInterface $db, string $company, string $schema): array;

    public function field(ConnectionInterface $db, string $company, string $id): ?stdClass;

    public function changeIndex(ConnectionInterface $db, string $company, string $id, array $changes): void;

    public function synchronizeRecord(ConnectionInterface $db, string $company, string $schema, stdClass $record): void;

    public function clearRecord(ConnectionInterface $db, string $company, string $id): void;

    public function backfillChunk(ConnectionInterface $db, string $company, stdClass $field, ?string $after): ?string;
}
