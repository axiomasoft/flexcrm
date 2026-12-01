<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Health\Actions;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Crm\Application\Health\Ports\AccountHealthRepository;
use FlexCrm\Modules\Crm\Application\Timeline\Services\TimelineAccess;
use FlexCrm\Modules\Crm\Domain\Timeline\TimelineTarget;

final readonly class ReadAccountHealthAction
{
    private const array FIELDS = [
        'crm_company_id', 'computed_score', 'engagement_score', 'pipeline_velocity_score', 'service_friction_score',
        'commercial_payment_score', 'effective_score', 'effective_band', 'active_override_id', 'computed_at',
    ];

    public function __construct(
        private AccessPipelinePort $access,
        private FieldPolicyEnforcerPort $fields,
        private TimelineAccess $records,
        private AccountHealthRepository $health,
        private TariffGatePort $tariffs,
    ) {}

    /** @return array<string, mixed>|null */
    public function execute(string $companyRecord): ?array
    {
        $target = new TimelineTarget('company', $companyRecord);
        [$companyView, $facts] = $this->records->prepare($target, 'view', self::FIELDS);
        $auth = $this->access->prepare('crm.deal.view', self::FIELDS, resource: $facts);
        $this->tariffs->requireFeature($auth->accountId, 'crm.account_health.enabled', minimumEpoch: $auth->policyEpoch);

        return $this->access->execute($auth, function ($db) use ($auth, $companyView, $facts, $target): ?array {
            $this->access->execute($companyView, fn () => $this->records->assertCurrent($target, $facts));
            $result = $this->health->find($db, $auth->companyId, $target->id);

            return $result === null ? null : $this->fields->projectRead($companyView->fields, $this->fields->projectRead($auth->fields, $result));
        });
    }
}
