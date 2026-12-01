<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\VerticalBlueprintRepository;
use FlexCrm\Modules\DynamicProcesses\Domain\SmartProcess\SmartProcessProblem;
use Illuminate\Database\ConnectionInterface;

final class PgVerticalBlueprintRepository implements VerticalBlueprintRepository
{
    public function register(ConnectionInterface $db, string $module, string $key, array $blueprint): void
    {
        $db->table('org.mod_records')->upsert([[
            'module_name' => $module, 'record_type' => 'blueprint', 'record_key' => $key,
            'meta' => json_encode($blueprint, JSON_THROW_ON_ERROR),
        ]], ['module_name', 'record_type', 'record_key'], ['meta']);
    }

    public function get(ConnectionInterface $db, string $module, string $key): array
    {
        $meta = $db->table('org.mod_records')->where([
            'module_name' => $module, 'record_type' => 'blueprint', 'record_key' => $key,
        ])->value('meta') ?? throw new SmartProcessProblem('sp_blueprint_not_found', 404);

        return json_decode($meta, true, flags: JSON_THROW_ON_ERROR);
    }
}
