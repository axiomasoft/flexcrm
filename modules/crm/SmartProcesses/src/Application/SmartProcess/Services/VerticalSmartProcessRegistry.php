<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Services;

use FlexCrm\Modules\SmartProcesses\Application\Schema\Services\FieldSchema;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Actions\CreateSmartProcessAction;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Ports\VerticalBlueprintRepository;
use FlexCrm\Modules\SmartProcesses\Contracts\VerticalSmartProcessRegistry as VerticalSmartProcessRegistryApi;
use FlexCrm\Modules\SmartProcesses\Domain\SmartProcess\EntityBlueprint;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use Illuminate\Database\ConnectionInterface;

final readonly class VerticalSmartProcessRegistry implements VerticalSmartProcessRegistryApi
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
            throw SmartProcessesProblems::fromCode('authorization_denied', 403);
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
            throw SmartProcessesProblems::fromCode('sp_invalid_blueprint');
        }
    }
}
