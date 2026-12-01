<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Actions;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\AccessControl\Contracts\DynamicPermissionRegistrarPort;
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
    private const string ENTITLEMENT = 'attributes.entities.custom_create';

    public function __construct(
        private SmartProcessAccess $access,
        private EntityCatalog $catalog,
        private FieldSchema $schema,
        private SmartProcessRepository $store,
        private TariffGatePort $tariff,
        private SmartProcessQuota $quota,
        private DynamicPermissionRegistrarPort $permissions,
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
            $limit = $this->tariff->withinRequest(static function (TariffGatePort $tariff) use ($auth): ?string {
                $tariff->requireFeature($auth->accountId, self::ENTITLEMENT, true, $auth->policyEpoch);

                return $tariff->limitFor($auth->accountId, self::ENTITLEMENT, true, $auth->policyEpoch, localEntityCap: true);
            });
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
            $entity = $this->store->entity($db, $auth->companyId, $input['slug']);
            $this->permissions->register($db, $auth->accountId, EntityCatalog::permissionKeys($entity));

            return $this->catalog->describe($db, $auth, $entity);
        });
    }
}
