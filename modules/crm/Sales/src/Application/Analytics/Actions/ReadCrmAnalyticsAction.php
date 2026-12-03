<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Analytics\Actions;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Sales\Application\Analytics\Ports\AnalyticsRepository;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Analytics\AnalyticsReport;

final readonly class ReadCrmAnalyticsAction
{
    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private AnalyticsRepository $analytics,
    ) {}

    /** @return list<array<string, mixed>> */
    public function execute(AnalyticsReport $report, ?string $date): array
    {
        $auth = $this->access->prepare('crm.deal.view', $report->fields(), collection: true);
        $unrestrictedCompany = in_array($auth->dataScope, ['company', 'holding_subtree', 'holding_all'], true)
            && $auth->stageScope === [] && $auth->condition === [];
        if (!$unrestrictedCompany) {
            throw SalesProblems::fromCode('authorization_denied', 403, 'Company-wide CRM analytics are unavailable in this role.');
        }
        $rows = $this->access->execute($auth, fn ($db): array => $this->analytics->read($db, $auth->companyId, $report, $date));

        return array_map(fn (array $row): array => $this->fields->projectRead($auth->fields, $row), $rows);
    }
}
