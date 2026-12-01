<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Kpi\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Tasks\Application\Kpi\Ports\PerformanceRepository;
use FlexCrm\Modules\Tasks\Application\Kpi\Services\TaskPerformanceProjector;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;

final readonly class ReadTaskPerformanceAction
{
    public function __construct(
        private ScopedDatabasePort $db,
        private TariffGatePort $tariffs,
        private AccessPipelinePort $access,
        private PerformanceRepository $performance,
    ) {}

    /** @return list<array<string, int|string>> */
    public function execute(?string $from = null, ?string $through = null): array
    {
        $scope = $this->db->run($this->db->scope(...));
        $company = $scope->scopeId;
        $actor = $scope->actorId;
        if ($company === null || $actor === null) {
            throw TaskRuleViolation::denied('authorization_denied', 'An active company and actor are required.');
        }

        // Every role is subject to the same account entitlement.
        $this->tariffs->requireFeature($scope->accountId, 'tasks.recurrence_dependencies_kpi');
        $today = TaskPerformanceProjector::utcDay(new DateTimeImmutable());
        $from ??= $today;
        $through ??= $today;
        $start = self::date($from);
        $end = self::date($through);
        if ($start > $end || $start->diff($end)->days > 365) {
            throw TaskRuleViolation::invalidInput('The performance date range is invalid.', 'validation_failed');
        }
        $grant = $this->access->prepare('tsk.task.view', [], feature: 'tasks.recurrence_dependencies_kpi',
            resource: ['company_id' => $company, 'owner_id' => $actor, 'assignee_id' => $actor]);

        return $this->access->execute($grant, fn (): array => $this->performance->performance($company, $actor, $from, $through));
    }

    public static function date(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value || (int) $date->format('Y') < 1) {
            throw TaskRuleViolation::invalidInput('Use an ISO calendar date.', 'validation_failed');
        }

        return $date;
    }
}
