<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Project\Ports;

use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;

interface PlanningRepository
{
    /** @return array<string, mixed> */
    public function find(PlanningResource $type, string $company, string $id, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function page(PlanningResource $type, string $company, ?string $after): array;

    /** @param array<string, mixed> $fields */
    public function insert(PlanningResource $type, string $company, array $fields): string;

    /** @param array<string, mixed> $fields */
    public function update(PlanningResource $type, string $company, string $id, array $fields): void;

    public function delete(PlanningResource $type, string $company, string $id): void;

    public function registerVerticalType(string $company, string $verticalKey, string $slug, ?string $parentTypeId): string;
}
