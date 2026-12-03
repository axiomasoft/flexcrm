<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Domain\ValueObjects\ProjectPrincipalUrn;

final readonly class ProjectMember
{
    /** @var list<string> */
    public const array ALLOWED_ROLES = [
        'project_owner',
        'project_moderator',
        'project_member',
        'external_guest',
    ];

    /** @var list<string> */
    public const array ALLOWED_GUEST_SCOPES = [
        'project_wide',
        'assigned_or_followed_only',
    ];

    public function __construct(
        public string $id,
        public string $projectId,
        public string $companyId,
        public string $userId,
        public string $projectRole,
        public string $guestScope = 'assigned_or_followed_only',
        public ?string $requiredAppSeat = null,
        public string $joinedAt = '',
    ) {
        if (! in_array($projectRole, self::ALLOWED_ROLES, true)) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_project_role',
                sprintf('Unsupported project member role "%s".', $projectRole),
            );
        }

        if (! in_array($guestScope, self::ALLOWED_GUEST_SCOPES, true)) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_guest_scope',
                sprintf('Unsupported project guest_scope "%s".', $guestScope),
            );
        }
    }

    #[\NoDiscard]
    public function isExternalGuest(): bool
    {
        return $this->projectRole === 'external_guest';
    }

    #[\NoDiscard]
    public function principalUrn(): ProjectPrincipalUrn
    {
        return ProjectPrincipalUrn::forProjectRole($this->projectId, $this->projectRole);
    }
}
