<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Contracts\KpiCalculator;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetMemberKpiInput
{
    public function __construct(
        #[FromRoute('memberId')]
        public string $memberId,
        #[FromQuery('from_date')]
        public string $fromDate,
        #[FromQuery('through_date')]
        public string $throughDate,
    ) {}
}

final readonly class GetMemberKpiOutput
{
    public function __construct(
        public string $memberId,
        public string $periodFrom,
        public string $periodThrough,
        public int $assignedCount,
        public int $submittedCount,
        public int $completedCount,
        public int $onTimeCount,
        public int $overdueCount,
        public int $reworkCount,
        public int $plannedSeconds,
        public int $loggedSeconds,
    ) {}
}

#[Operation(
    id: 'tasks.kpi.get_member',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Get member task KPI summary strictly in integer seconds (planned/logged/overdue)',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/kpi/members/{memberId}')]
#[ExposeWire(path: '/internal/v1/tasks/kpi/get-member', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'tasks_get_member_kpi',
    description: 'Get member KPI totals (planned/logged seconds, completed, on-time, overdue) strictly in whole integer seconds.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.kpi.enabled')]
#[RequiresPermission('tasks.kpi.view')]
final readonly class GetMemberKpiQuery
{
    private const string DATE_PATTERN = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/';

    public function __construct(
        private KpiCalculator $kpiCalculator,
    ) {}

    #[\NoDiscard]
    public function execute(GetMemberKpiInput $in, OperationContext $ctx): GetMemberKpiOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Reading member KPI requires an active company.',
        );

        if (preg_match(self::DATE_PATTERN, $in->fromDate) !== 1
            || preg_match(self::DATE_PATTERN, $in->throughDate) !== 1
            || $in->fromDate > $in->throughDate) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_kpi_period',
                detail: 'from_date and through_date must be valid YYYY-MM-DD dates with from_date <= through_date.',
            );
        }

        $report = $this->kpiCalculator->computeForMember(
            companyId: $companyId,
            memberId: strtolower(trim($in->memberId)),
            fromDate: $in->fromDate,
            throughDate: $in->throughDate,
        );

        return new GetMemberKpiOutput(
            memberId: $report->memberId,
            periodFrom: $report->periodFrom,
            periodThrough: $report->periodThrough,
            assignedCount: $report->assignedCount,
            submittedCount: $report->submittedCount,
            completedCount: $report->completedCount,
            onTimeCount: $report->onTimeCount,
            overdueCount: $report->overdueCount,
            reworkCount: $report->reworkCount,
            plannedSeconds: $report->plannedSeconds->seconds,
            loggedSeconds: $report->loggedSeconds->seconds,
        );
    }
}
