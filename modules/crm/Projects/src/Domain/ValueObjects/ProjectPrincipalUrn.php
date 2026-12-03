<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Domain\ValueObjects;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Stringable;

/**
 * O(1) Principal-Group URN value object (`ADR-N14`, `CF-16`):
 * - Project role group: `urn:flex:project:{project_id}:{owner|moderator|member|guest}`
 * - Organization department ltree: `urn:flex:org:dept:{ltree}`
 */
final readonly class ProjectPrincipalUrn implements Stringable
{
    public const string KIND_PROJECT_ROLE = 'project_role';

    public const string KIND_DEPARTMENT = 'org_department';

    public const string ROLE_OWNER = 'owner';

    public const string ROLE_MODERATOR = 'moderator';

    public const string ROLE_MEMBER = 'member';

    public const string ROLE_GUEST = 'guest';

    /** @var list<string> */
    public const array CANONICAL_URN_ROLES = [
        self::ROLE_OWNER,
        self::ROLE_MODERATOR,
        self::ROLE_MEMBER,
        self::ROLE_GUEST,
    ];

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    private const string LTREE_PATTERN = '/\A[A-Za-z0-9_]{1,256}(\.[A-Za-z0-9_]{1,256})*\z/';

    private const string PROJECT_URN_PATTERN = '/\Aurn:flex:project:([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}):(owner|moderator|member|guest)\z/';

    private const string DEPT_URN_PATTERN = '/\Aurn:flex:org:dept:([A-Za-z0-9_]{1,256}(?:\.[A-Za-z0-9_]{1,256})*)\z/';

    private function __construct(
        public string $value,
        public string $kind,
        public ?string $projectId,
        public ?string $urnRole,
        public ?string $deptPath,
    ) {}

    #[\NoDiscard]
    public static function forProjectRole(string $projectId, string $role): self
    {
        $normalizedProjectId = strtolower(trim($projectId));
        if (preg_match(self::UUID_PATTERN, $normalizedProjectId) !== 1) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_principal_urn',
                'Project Principal URN requires a valid project UUID.',
            );
        }

        $urnRole = self::normalizeRoleToUrnSuffix($role);

        return new self(
            value: sprintf('urn:flex:project:%s:%s', $normalizedProjectId, $urnRole),
            kind: self::KIND_PROJECT_ROLE,
            projectId: $normalizedProjectId,
            urnRole: $urnRole,
            deptPath: null,
        );
    }

    /**
     * Returns all 4 immutable O(1) role Principal-Group URNs for a project.
     *
     * @return array{owner: string, moderator: string, member: string, guest: string}
     */
    #[\NoDiscard]
    public static function allProjectRoleUrns(string $projectId): array
    {
        return [
            self::ROLE_OWNER => self::forProjectRole($projectId, self::ROLE_OWNER)->value,
            self::ROLE_MODERATOR => self::forProjectRole($projectId, self::ROLE_MODERATOR)->value,
            self::ROLE_MEMBER => self::forProjectRole($projectId, self::ROLE_MEMBER)->value,
            self::ROLE_GUEST => self::forProjectRole($projectId, self::ROLE_GUEST)->value,
        ];
    }

    #[\NoDiscard]
    public static function forDepartment(string $deptPath): self
    {
        $trimmed = trim($deptPath);
        if (preg_match(self::LTREE_PATTERN, $trimmed) !== 1) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_principal_urn',
                'Department Principal URN requires a valid ltree path.',
            );
        }

        return new self(
            value: 'urn:flex:org:dept:'.$trimmed,
            kind: self::KIND_DEPARTMENT,
            projectId: null,
            urnRole: null,
            deptPath: $trimmed,
        );
    }

    #[\NoDiscard]
    public static function parse(string $urn): self
    {
        $trimmed = trim($urn);
        if (preg_match(self::PROJECT_URN_PATTERN, $trimmed, $m) === 1) {
            return self::forProjectRole($m[1], $m[2]);
        }

        if (preg_match(self::DEPT_URN_PATTERN, $trimmed, $m) === 1) {
            return self::forDepartment($m[1]);
        }

        throw new DomainProblem(
            ProblemCategory::Validation,
            'projects.invalid_principal_urn',
            sprintf('Malformed project or department Principal-Group URN "%s".', $trimmed),
        );
    }

    #[\NoDiscard]
    public static function normalizeRoleToUrnSuffix(string $role): string
    {
        return match (strtolower(trim($role))) {
            'owner', 'project_owner' => self::ROLE_OWNER,
            'moderator', 'project_moderator' => self::ROLE_MODERATOR,
            'member', 'project_member' => self::ROLE_MEMBER,
            'guest', 'external_guest' => self::ROLE_GUEST,
            default => throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_project_role',
                sprintf('Unsupported project role "%s" for Principal-Group URN.', $role),
            ),
        };
    }

    #[\NoDiscard]
    public static function normalizeToDatabaseRole(string $role): string
    {
        return match (self::normalizeRoleToUrnSuffix($role)) {
            self::ROLE_OWNER => 'project_owner',
            self::ROLE_MODERATOR => 'project_moderator',
            self::ROLE_MEMBER => 'project_member',
            self::ROLE_GUEST => 'external_guest',
        };
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
