<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Queries;

use Closure;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

final readonly class GetEmployeeProfileInput
{
    public function __construct(
        public string $userUuid,
    ) {}
}

final readonly class GetEmployeeProfileOutput
{
    public function __construct(
        public string $userUuid,
        public string $displayName,
        public ?string $jobTitle,
        public ?string $primaryDepartmentId,
        public string $membershipStatus,
    ) {}
}

#[Operation(
    id: 'org.members.get_profile',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    summary: 'Read a company member profile card with active department and seat state.',
)]
#[ExposeMcp(
    name: 'org_get_employee_profile',
    description: 'Read company employee profile metadata, job title, primary department, and seat state.',
    readOnlyHint: true,
)]
#[RequiresPermission('org.member.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class GetEmployeeProfileQuery
{
    /**
     * @param ?Closure(string, string): ?array{display_name: string, job_title: ?string, primary_department_id: ?string, status: string} $profileReader
     */
    public function __construct(
        private ?Closure $profileReader = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetEmployeeProfileInput $in, OperationContext $ctx): GetEmployeeProfileOutput
    {
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'org.active_company_required',
            detail: 'Reading an employee profile requires an active company context.',
        );

        if ($this->profileReader === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'org.member_profile_reader_unbound',
                detail: 'Employee profile reader is not bound in the current runtime context.',
            );
        }

        $row = ($this->profileReader)($companyId, $in->userUuid);
        if ($row === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'org.member_not_found',
                detail: 'Employee profile was not found in the active company.',
            );
        }

        return new GetEmployeeProfileOutput(
            userUuid: $in->userUuid,
            displayName: (string) $row['display_name'],
            jobTitle: $row['job_title'],
            primaryDepartmentId: $row['primary_department_id'],
            membershipStatus: (string) $row['status'],
        );
    }
}
