<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Wakeups\Services;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Sales\Application\Analytics\Ports\AnalyticsRepository;
use FlexCrm\Modules\Sales\Application\Health\Ports\AccountHealthRepository;
use FlexCrm\Modules\Sales\Application\Wakeups\Actions\SweepRelationsAction;
use FlexCrm\Modules\Sales\Application\Wakeups\Ports\CrmWakeupRepository;
use FlexCrm\Modules\Sales\Domain\Health\HealthScores;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use LogicException;

final readonly class CrmWakeupHandler implements WakeupHandlerInterface
{
    public function __construct(
        private WakeupTypeRegistry $kind,
        private CrmWakeupRepository $crm,
        private AnalyticsRepository $analytics,
        private SweepRelationsAction $relations,
        private AccountHealthRepository $health,
    ) {}

    public function type(): WakeupTypeRegistry
    {
        return $this->kind;
    }

    public function handle(ConnectionInterface $db, ScopeContext $scope, WakeupContext $lease): WakeupOutcome
    {
        $job = $lease->wakeup;
        $company = $lease->companyId;
        $input = $job->payload;
        switch ($this->kind) {
            case WakeupTypeRegistry::TimelinePartitionEnsure:
                $this->crm->ensureTimelineHorizon($db);
                break;
            case WakeupTypeRegistry::RottenCheck:
                $this->crm->checkRotten(
                    $db,
                    $company,
                    $job->entityId,
                    $job->dueAt,
                    is_string($input->anchor_at ?? null) ? $input->anchor_at : null,
                    is_string($input->stage_id ?? null) ? $input->stage_id : null,
                );
                break;
            case WakeupTypeRegistry::RequestSla:
                $this->crm->markRequestSla($db, $company, $job->entityId);
                break;
            case WakeupTypeRegistry::RelationsIntegritySweep:
                $this->relations->execute($db, $company, is_string($input->after ?? null) ? $input->after : null);
                break;
            case WakeupTypeRegistry::AnalyticsRollup:
                $timezone = $input->timezone ?? 'UTC';
                if (!is_string($timezone)) {
                    throw new InvalidArgumentException('Invalid company timezone.');
                }
                $this->analytics->refreshDaily($db, $company, self::companyTime($job->dueAt, $timezone));
                break;
            case WakeupTypeRegistry::ForecastEod:
                $timezone = $input->timezone ?? 'UTC';
                if (!is_string($timezone)) {
                    throw new InvalidArgumentException('Invalid company timezone.');
                }
                $day = self::companyTime($job->dueAt, $timezone);
                if ($job->dueAt < $day->setTime(23, 55)) {
                    throw new InvalidArgumentException('EOD forecast must be scheduled at or after 23:55 company time.');
                }
                $this->analytics->closeForecast($db, $company, $day);
                break;
            case WakeupTypeRegistry::QuotaReconcile:
                $this->crm->reconcileQuotas($db, $company);
                break;
            case WakeupTypeRegistry::HealthOverrideExpire:
                $this->health->expireOverrides($db, $company, $job->entityId);
                break;
            case WakeupTypeRegistry::AccountHealthRecalc:
                if (!$this->health->isFeatureEnabled($db, $scope->accountId, 'crm.account_health.enabled')) {
                    return WakeupOutcome::Obsolete;
                }
                foreach (['engagement_score', 'pipeline_velocity_score', 'service_friction_score', 'commercial_payment_score'] as $field) {
                    if (!is_int($input->{$field} ?? null)) {
                        throw new InvalidArgumentException('Account health wakeup requires integer component scores.');
                    }
                }
                $this->health->refresh($db, $company, $job->entityId, new HealthScores(
                    $input->engagement_score, $input->pipeline_velocity_score, $input->service_friction_score,
                    $input->commercial_payment_score,
                ));
                break;
            default:
                throw new LogicException('Unsupported CRM wakeup type.');
        }

        return WakeupOutcome::Done;
    }

    private static function companyTime(DateTimeImmutable $instant, string $timezone): DateTimeImmutable
    {
        if (!in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidArgumentException('Invalid company timezone.');
        }

        return $instant->setTimezone(new DateTimeZone($timezone));
    }
}
