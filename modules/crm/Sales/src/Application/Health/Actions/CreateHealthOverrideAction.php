<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Health\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Sales\Application\Health\Ports\AccountHealthRepository;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Sales\Application\Timeline\Services\TimelineAccess;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use stdClass;

final readonly class CreateHealthOverrideAction
{
    public function __construct(
        private AccessPipeline $access,
        private TimelineAccess $records,
        private AccountHealthRepository $health,
        private TariffGatePort $tariffs,
        private WakeupScheduler $wakeups,
        private SalesCommandReplay $replay,
    ) {}

    /** @return array{id: string} */
    public function execute(string $companyRecord, ?int $score, ?string $band, string $reason, DateTimeImmutable $expiresAt, array $command): array
    {
        $target = new TimelineTarget('company', $companyRecord);
        $input = ['override_score' => $score, 'override_band' => $band, 'reason' => $reason, 'expires_at' => $expiresAt->format('Y-m-d\TH:i:s.uP')];
        [$companyEdit, $facts] = $this->records->prepare($target, 'edit', array_keys($input), $input);
        $auth = $this->access->prepare('crm.deal.view', [], resource: $facts);
        $this->tariffs->requireFeature($auth->accountId, 'crm.account_health.enabled', write: true, minimumEpoch: $auth->policyEpoch);

        return $this->access->execute($companyEdit, function ($db) use ($auth, $companyEdit, $facts, $target, $score, $band, $reason, $expiresAt, $command): array {
            $this->records->assertCurrent($target, $facts);
            $this->access->execute($auth, static fn () => null);

            return $this->replay->execute($companyEdit->companyId, 'health:override:'.$companyEdit->actorId, $command,
                function () use ($db, $companyEdit, $target, $score, $band, $reason, $expiresAt): array {
                    $id = $this->health->createOverride($db, $companyEdit->companyId, $target->id, $companyEdit->actorId,
                        $score, $band, $reason, $expiresAt);
                    $this->wakeups->schedule($db, $companyEdit->companyId, new WakeupSchedule(
                        WakeupTypeRegistry::HealthOverrideExpire, 'health-override:'.$id, 'company', $target->id,
                        $expiresAt, new stdClass(),
                    ));

                    return ['id' => $id];
                });
        });
    }
}
