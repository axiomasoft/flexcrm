<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Contracts;

interface ProjectRecords
{
    /** @return list<array<string, mixed>> */
    public function pageProjects(?string $after = null): array;

    /** @return array<string, mixed> */
    public function readProject(string $id): array;

    /** @param array<string, mixed> $fields */
    public function createProject(array $fields): string;

    /** @param array<string, mixed> $fields */
    public function updateProject(string $id, array $fields): void;

    public function deleteProject(string $id): void;
}
