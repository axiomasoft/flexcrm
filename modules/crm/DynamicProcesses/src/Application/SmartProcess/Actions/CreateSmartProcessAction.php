<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Actions;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\DynamicProcesses\Application\Schema\Services\FieldSchema;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessQuota;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessRepository;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Services\EntityCatalog;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Services\SmartProcessAccess;
use FlexCrm\Modules\DynamicProcesses\Domain\SmartProcess\EntityBlueprint;
use FlexCrm\Modules\DynamicProcesses\Domain\SmartProcess\SmartProcessProblem;
use Illuminate\Database\ConnectionInterface;

final readonly class CreateSmartProcessAction
{
    public function __construct(
        private SmartProcessAccess $access,
        private EntityCatalog $catalog,
        private FieldSchema $schema,
        private SmartProcessRepository $store,
        private TariffGatePort $tariff,
        private SmartProcessQuota $quota,
    ) {}

    public function execute(array $input, ?string $vertical = null): array
    {
        EntityBlueprint::validate($input, true);
        $fields = $this->schema->parse($input['fields'] ?? []);
        $stages = $input['stages'] ?? [['slug' => 'new', 'name' => 'New', 'kind' => 'initial']];
        EntityBlueprint::stages($stages, array_keys($fields));
        $auth = $this->catalog->prepare('create', $input);
        $limit = null;
        if ($vertical === null) {
            $feature = SmartProcessAccess::FEATURE;
            $this->tariff->requireFeature($auth->accountId, $feature, true, $auth->policyEpoch);
            $limit = $this->tariff->limitFor($auth->accountId, $feature.'.max', true, $auth->policyEpoch, localEntityCap: true);
            if ($limit === '0') {
                throw new SmartProcessProblem('tariff_feature_disabled', 403);
            }
            if ($limit !== null && $limit !== '5') {
                throw new SmartProcessProblem('entitlement_unverifiable', 403);
            }
        }

        return $this->access->run($auth, function (ConnectionInterface $db) use ($auth, $input, $fields, $stages, $vertical, $limit): array {
            if ($vertical === null) {
                $this->quota->change($db, 1, $limit);
            }
            $id = $this->store->createEntity($db, $auth->companyId, array_intersect_key($input, array_flip(EntityBlueprint::PROPERTIES)), $fields, $vertical);
            $this->store->saveStages($db, $auth->companyId, $id, $stages);

            return $this->catalog->describe($db, $auth, $this->store->entity($db, $auth->companyId, $input['slug']));
        });
    }
}
