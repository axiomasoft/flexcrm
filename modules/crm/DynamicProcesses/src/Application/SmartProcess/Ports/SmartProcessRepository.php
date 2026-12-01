<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports;

use Illuminate\Database\ConnectionInterface;
use stdClass;

interface SmartProcessRepository
{
    public function entities(ConnectionInterface $db, string $company, ?string $after): array;

    public function entity(ConnectionInterface $db, string $company, string $slug, bool $lock = false): stdClass;

    public function createEntity(ConnectionInterface $db, string $company, array $input, array $fields, ?string $vertical): string;

    public function updateEntity(ConnectionInterface $db, string $company, string $id, array $changes): void;

    public function stages(ConnectionInterface $db, string $company, string $entity): array;

    public function saveStages(ConnectionInterface $db, string $company, string $entity, array $stages): void;

    public function record(ConnectionInterface $db, string $company, string $entity, string $id, bool $lock = false): stdClass;

    public function insertRecord(ConnectionInterface $db, string $company, string $entity, array $data): stdClass;

    public function updateRecord(ConnectionInterface $db, string $company, string $id, array $changes): void;

    public function transitionRecord(ConnectionInterface $db, stdClass $record, string $target): void;

    public function archiveRecord(ConnectionInterface $db, string $company, string $id, int $version): void;
}
