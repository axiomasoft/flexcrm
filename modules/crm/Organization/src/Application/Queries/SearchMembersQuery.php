<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class SearchMembersInput
{
    public function __construct(
        public string $query = '',
        public ?string $departmentId = null,
        public int $limit = 25,
    ) {}
}

final readonly class OrgMemberHitItem
{
    public function __construct(
        public string $userUuid,
        public string $displayName,
        public ?string $jobTitle,
        public ?string $primaryDepartmentId,
    ) {}
}

final readonly class SearchMembersOutput
{
    /**
     * @param list<OrgMemberHitItem> $members
     */
    public function __construct(
        public array $members,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'org.members.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    summary: 'Search company members by display name or department inside active scope.',
)]
#[ExposeMcp(
    name: 'org_search_members',
    description: 'Search employees in the active company by name filter or department UUID.',
    readOnlyHint: true,
)]
#[RequiresPermission('org.member.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class SearchMembersQuery
{
    /**
     * @param ?Closure(string, string, ?string, int): list<array{user_uuid: string, display_name: string, job_title: ?string, primary_department_id: ?string}> $memberSearcher
     */
    public function __construct(
        private ?Closure $memberSearcher = null,
    ) {}

    #[\NoDiscard]
    public function execute(SearchMembersInput $in, OperationContext $ctx): SearchMembersOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'org.active_company_required',
            detail: 'Searching organization members requires an active company context.',
        );

        if ($this->memberSearcher === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'org.member_search_unbound',
                detail: 'Organization member search port is not bound in the current runtime context.',
            );
        }

        $limit = max(1, min(100, $in->limit));
        $rows = ($this->memberSearcher)($companyId, trim($in->query), $in->departmentId, $limit);
        $items = [];
        foreach ($rows as $row) {
            $items[] = new OrgMemberHitItem(
                userUuid: (string) $row['user_uuid'],
                displayName: (string) $row['display_name'],
                jobTitle: $row['job_title'],
                primaryDepartmentId: $row['primary_department_id'],
            );
        }

        return new SearchMembersOutput(
            members: $items,
            totalCount: count($items),
        );
    }
}
