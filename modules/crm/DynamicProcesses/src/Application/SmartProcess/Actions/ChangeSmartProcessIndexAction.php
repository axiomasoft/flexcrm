<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Actions;

use FlexCrm\Modules\DynamicProcesses\Application\Schema\Actions\SetFieldIndexAction;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessRepository;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Services\EntityCatalog;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Services\SmartProcessAccess;
use Illuminate\Database\ConnectionInterface;

final readonly class ChangeSmartProcessIndexAction
{
    public function __construct(
        private SmartProcessAccess $access,
        private EntityCatalog $catalog,
        private SmartProcessRepository $store,
        private SetFieldIndexAction $index,
    ) {}

    public function execute(string $slug, string $key, array $input): array
    {
        $auth = $this->catalog->prepare(input: $input);

        return $this->access->run($auth, function (ConnectionInterface $db) use ($auth, $slug, $key, $input): array {
            $entity = $this->store->entity($db, $auth->companyId, $slug, true);
            $state = $this->index->execute($db, $auth->companyId, $entity->field_schema_id, $key,
                $input['is_indexed'], $input['is_unique'] ?? false, $input['is_trgm_indexed'] ?? false);

            return ['index_state' => $state];
        });
    }
}
