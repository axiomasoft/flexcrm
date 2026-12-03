<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Services;

use FlexCrm\Modules\SmartProcesses\Application\Projection\Ports\ProjectionRepository;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Actions\CreateSmartProcessAction;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Ports\SmartProcessQuota;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Ports\SmartProcessRepository;
use FlexCrm\Modules\SmartProcesses\Contracts\SmartProcessRegistry as SmartProcessRegistryApi;
use FlexCrm\Modules\SmartProcesses\Domain\SmartProcess\EntityBlueprint;
use Illuminate\Database\ConnectionInterface;

final readonly class SmartProcessRegistry implements SmartProcessRegistryApi
{
    public function __construct(
        private CreateSmartProcessAction $create,
        private SmartProcessAccess $access,
        private EntityCatalog $catalog,
        private SmartProcessRepository $store,
        private ProjectionRepository $fields,
        private SmartProcessQuota $quota,
    ) {}

    public function create(array $input): array
    {
        return $this->create->execute($input);
    }

    public function get(string $slug): array
    {
        $auth = $this->catalog->prepare();

        return $this->access->run($auth, fn (ConnectionInterface $db): array =>
            $this->catalog->describe($db, $auth, $this->store->entity($db, $auth->companyId, $slug)));
    }

    public function list(?string $after = null): array
    {
        $auth = $this->catalog->prepare();

        return $this->access->run($auth, fn (ConnectionInterface $db): array => array_map(
            fn (object $row): array => $this->catalog->describe($db, $auth, $row, false),
            $this->store->entities($db, $auth->companyId, $after),
        ));
    }

    public function update(string $slug, array $input): array
    {
        EntityBlueprint::validate($input, false);
        $auth = $this->catalog->prepare(input: $input);

        return $this->access->run($auth, function (ConnectionInterface $db) use ($auth, $slug, $input): array {
            $company = $auth->companyId;
            $entity = $this->store->entity($db, $company, $slug, true);
            $this->fields->lockSchema($db, $entity->field_schema_id, true);
            if (isset($input['stages'])) {
                $fields = $this->fields->fields($db, $company, $entity->field_schema_id);
                EntityBlueprint::stages($input['stages'], array_keys($fields));
                $this->store->saveStages($db, $company, $entity->id, $input['stages']);
            }
            $this->store->updateEntity($db, $company, $entity->id, array_intersect_key($input, array_flip(EntityBlueprint::PROPERTIES)));

            return $this->catalog->describe($db, $auth, $this->store->entity($db, $company, $slug));
        });
    }

    public function archive(string $slug): void
    {
        $auth = $this->catalog->prepare(input: []);
        $this->access->run($auth, function (ConnectionInterface $db) use ($auth, $slug): void {
            $entity = $this->store->entity($db, $auth->companyId, $slug, true);
            $this->fields->lockSchema($db, $entity->field_schema_id, true);
            if ($entity->source === 'custom') {
                $this->quota->change($db, -1, null);
            }
            $this->store->updateEntity($db, $auth->companyId, $entity->id, ['is_archived' => true]);
        });
    }
}
