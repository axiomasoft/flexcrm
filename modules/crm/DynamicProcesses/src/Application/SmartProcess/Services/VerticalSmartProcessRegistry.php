<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Services;

use FlexCrm\Modules\DynamicProcesses\Application\Schema\Services\FieldSchema;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Actions\CreateSmartProcessAction;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\VerticalBlueprintRepository;
use FlexCrm\Modules\DynamicProcesses\Contracts\VerticalSmartProcessRegistryPort;
use FlexCrm\Modules\DynamicProcesses\Domain\SmartProcess\EntityBlueprint;
use FlexCrm\Modules\DynamicProcesses\Domain\SmartProcess\SmartProcessProblem;
use Illuminate\Database\ConnectionInterface;

final readonly class VerticalSmartProcessRegistry implements VerticalSmartProcessRegistryPort
{
    public function __construct(
        private SmartProcessAccess $access,
        private EntityCatalog $catalog,
        private FieldSchema $schema,
        private VerticalBlueprintRepository $blueprints,
        private CreateSmartProcessAction $create,
    ) {}

    public function register(string $module, string $key, array $blueprint): void
    {
        $this->assertKey($module, $key);
        EntityBlueprint::validate($blueprint, true);
        $fields = $this->schema->parse($blueprint['fields'] ?? []);
        if (isset($blueprint['stages'])) {
            EntityBlueprint::stages($blueprint['stages'], array_keys($fields));
        }
        $auth = $this->catalog->prepare(input: $blueprint);
        if ($auth->dataScope !== 'holding_all') {
            throw new SmartProcessProblem('authorization_denied', 403);
        }
        $this->access->run($auth, function (ConnectionInterface $db) use ($module, $key, $blueprint): void {
            $this->blueprints->register($db, $module, $key, $blueprint);
        });
    }

    public function install(string $module, string $key): array
    {
        $this->assertKey($module, $key);
        $auth = $this->catalog->prepare('create', []);
        $blueprint = $this->access->run($auth, fn (ConnectionInterface $db): array => $this->blueprints->get($db, $module, $key));

        return $this->create->execute($blueprint, $module.':'.$key);
    }

    private function assertKey(string $module, string $key): void
    {
        if (preg_match('/\A[a-z][a-z0-9_.-]{0,159}\z/', $module) !== 1 || !EntityBlueprint::slug($key)) {
            throw new SmartProcessProblem('sp_invalid_blueprint');
        }
    }
}
