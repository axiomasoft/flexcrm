<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;

/**
 * Validated input DTO for `workflows.signing.personnel.create`.
 */
final readonly class PreparePersonnelCaseInput
{
    public const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    public const int MAX_DEPARTMENTS = 50;

    /**
     * @param list<string> $employeeIds Optional resolved employee IDs for deterministic audience binding
     */
    public function __construct(
        public string $snapshotRef,
        public string $templateRevision,
        public int $routeVersion,
        public bool $confirmed,
        public ?string $legalEntityRef = null,
        public ?string $dueAt = null,
        public array $employeeIds = [],
    ) {
        self::assertUuid($snapshotRef, 'snapshotRef');
        self::assertUuid($templateRevision, 'templateRevision');
        if ($routeVersion < 1) {
            throw WorkflowsProblems::fromCode('invalid_route_version', 422, 'routeVersion must be a positive integer.');
        }
        if (!$confirmed) {
            throw WorkflowsProblems::fromCode('confirmation_required', 422, 'confirmed must be true to start personnel batch preparation.');
        }
        if ($legalEntityRef !== null) {
            self::assertUuid($legalEntityRef, 'legalEntityRef');
        }
        foreach ($employeeIds as $idx => $employeeId) {
            self::assertUuid($employeeId, sprintf('employeeIds.%d', $idx));
        }
    }

    /** @return array<string, mixed> */
    public function canonicalPayload(): array
    {
        $employees = array_values(array_unique(array_map('strtolower', $this->employeeIds)));
        sort($employees);

        return array_filter([
            'confirmed' => $this->confirmed,
            'dueAt' => $this->dueAt,
            'employeeIds' => $employees !== [] ? $employees : null,
            'legalEntityRef' => $this->legalEntityRef !== null ? strtolower($this->legalEntityRef) : null,
            'routeVersion' => $this->routeVersion,
            'snapshotRef' => strtolower($this->snapshotRef),
            'templateRevision' => strtolower($this->templateRevision),
        ], static fn (mixed $v): bool => $v !== null);
    }

    public static function assertUuid(string $value, string $field): void
    {
        if (preg_match(self::UUID_PATTERN, $value) !== 1) {
            throw WorkflowsProblems::fromCode('invalid_uuid', 422, sprintf('Field %s must be a valid UUID.', $field));
        }
    }
}

/**
 * Validated input DTO for `workflows.signing.personnel.preview`.
 */
final readonly class PersonnelCasePreviewInput
{
    /** @param list<string> $departmentIds */
    public function __construct(
        public string $legalEntityRef,
        public string $effectiveAt,
        public array $departmentIds,
        public string $templateRevision,
        public int $routeVersion,
        public ?string $dueAt = null,
    ) {
        PreparePersonnelCaseInput::assertUuid($legalEntityRef, 'legalEntityRef');
        PreparePersonnelCaseInput::assertUuid($templateRevision, 'templateRevision');
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $effectiveAt) !== 1) {
            throw WorkflowsProblems::fromCode('invalid_effective_at', 422, 'effectiveAt must be an ISO date (YYYY-MM-DD).');
        }
        if ($departmentIds === [] || count($departmentIds) > PreparePersonnelCaseInput::MAX_DEPARTMENTS) {
            throw WorkflowsProblems::fromCode('invalid_department_ids', 422, 'departmentIds must contain between 1 and 50 UUIDs.');
        }
        foreach ($departmentIds as $idx => $deptId) {
            PreparePersonnelCaseInput::assertUuid($deptId, sprintf('departmentIds.%d', $idx));
        }
        if ($routeVersion < 1) {
            throw WorkflowsProblems::fromCode('invalid_route_version', 422, 'routeVersion must be a positive integer.');
        }
    }

    /** @return array<string, mixed> */
    public function canonicalPayload(): array
    {
        $departments = array_values(array_unique(array_map('strtolower', $this->departmentIds)));
        sort($departments);

        return array_filter([
            'departmentIds' => $departments,
            'dueAt' => $this->dueAt,
            'effectiveAt' => $this->effectiveAt,
            'legalEntityRef' => strtolower($this->legalEntityRef),
            'routeVersion' => $this->routeVersion,
            'templateRevision' => strtolower($this->templateRevision),
        ], static fn (mixed $v): bool => $v !== null);
    }
}
