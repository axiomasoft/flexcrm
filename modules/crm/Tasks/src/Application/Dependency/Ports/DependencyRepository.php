<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dependency\Ports;

use FlexCrm\Modules\Tasks\Domain\Dependency\DependencyType;

interface DependencyRepository
{
    public function lockCompanyGraph(string $company): void;

    public function countInProject(string $company, string $project): int;

    public function wouldCycle(string $company, string $project, string $predecessor, string $successor): bool;

    public function insert(string $company, string $project, string $predecessor, string $successor, DependencyType $type, int $lag): string;

    public function delete(string $company, string $project, string $predecessor, string $successor): ?string;
}
