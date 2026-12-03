<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Domain\ValueObjects\ProjectPrincipalUrn;

final readonly class Project
{
    /** @var list<string> */
    public const array ALLOWED_KINDS = ['project', 'workgroup', 'scrum', 'extranet'];

    /** @var list<string> */
    public const array ALLOWED_VISIBILITIES = ['private', 'internal_company', 'public_portal'];

    /** @var list<string> */
    public const array ALLOWED_STATUSES = ['active', 'on_hold', 'completed', 'archived', 'legal_hold'];

    /** @var list<string> */
    public const array ALLOWED_PROVISIONING_STATES = ['provisioning', 'ready', 'degraded'];

    private const string CODE_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9_-]{1,31}\z/';

    /**
     * @param array<string, mixed> $features
     * @param array<string, mixed> $scrumConfig
     * @param array<string, mixed> $customFields
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $code,
        public string $title,
        public string $kind,
        public string $visibility,
        public string $status,
        public string $driveId,
        public string $chatSpaceId,
        public string $feedGroupId,
        public string $provisioningState,
        public int $aclEpoch,
        public int $version,
        public string $ownerUserId,
        public array $features = [],
        public array $scrumConfig = [],
        public array $customFields = [],
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
        if (trim($title) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'projects.empty_title', 'Project title must not be empty.');
        }

        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'projects.invalid_code', 'Project code must match 2..32 alphanumeric/dash/underscore characters.');
        }

        if (! in_array($kind, self::ALLOWED_KINDS, true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'projects.invalid_kind', sprintf('Invalid project kind "%s".', $kind));
        }

        if (! in_array($visibility, self::ALLOWED_VISIBILITIES, true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'projects.invalid_visibility', sprintf('Invalid project visibility "%s".', $visibility));
        }

        if (! in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'projects.invalid_status', sprintf('Invalid project status "%s".', $status));
        }

        if (! in_array($provisioningState, self::ALLOWED_PROVISIONING_STATES, true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'projects.invalid_provisioning_state', sprintf('Invalid provisioning state "%s".', $provisioningState));
        }

        if ($aclEpoch < 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'projects.invalid_acl_epoch', 'Project acl_epoch must be >= 1.');
        }

        if ($version < 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'projects.invalid_version', 'Project version must be >= 1.');
        }
    }

    #[\NoDiscard]
    public function isLegalHold(): bool
    {
        return $this->status === 'legal_hold';
    }

    public function assertMutable(): void
    {
        if ($this->isLegalHold()) {
            throw new DomainProblem(
                ProblemCategory::Conflict,
                'projects.legal_hold_immutable',
                'Project under legal_hold cannot be modified or deleted.',
                context: ['project_id' => $this->id],
            );
        }
    }

    /**
     * @return array{owner: string, moderator: string, member: string, guest: string}
     */
    #[\NoDiscard]
    public function principalGroupUrns(): array
    {
        return ProjectPrincipalUrn::allProjectRoleUrns($this->id);
    }
}
