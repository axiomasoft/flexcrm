<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Infrastructure\Organization;

use Closure;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentNode;
use FlexCrm\Modules\Settings\Domain\Contracts\DepartmentHierarchyReader;

/**
 * Bridges `Settings` department `ltree` path resolution to `Organization` without leaking
 * `Organization` internal persistence classes across module boundaries.
 */
final readonly class OrganizationDepartmentHierarchyAdapter implements DepartmentHierarchyReader
{
    /**
     * @param (Closure(string, string): (?string|DepartmentNode))|null $departmentLookup
     */
    public function __construct(
        private ?Closure $departmentLookup = null,
    ) {}

    public function getDeptPath(string $companyId, string $departmentId): ?string
    {
        if ($companyId === '' || $departmentId === '' || $this->departmentLookup === null) {
            return null;
        }

        $result = ($this->departmentLookup)($companyId, $departmentId);
        if ($result instanceof DepartmentNode) {
            return $result->path !== '' ? $result->path : null;
        }

        return is_string($result) && $result !== '' ? $result : null;
    }
}
