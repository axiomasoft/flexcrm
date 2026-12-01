<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

use Illuminate\Database\Connection;

interface CalendarDirectoryStore
{
    public function save(Connection $db, string $company, string $id, array $fields): void;

    public function delete(Connection $db, string $company, string $id): void;

    public function share(Connection $db, string $company, string $id, array $share): void;

    public function resources(Connection $db, array $calendars): array;

    public function resource(Connection $db, string $id): object;

    public function saveResource(Connection $db, string $company, string $id, array $fields): void;

    public function deleteResource(Connection $db, string $company, string $id): void;
}
