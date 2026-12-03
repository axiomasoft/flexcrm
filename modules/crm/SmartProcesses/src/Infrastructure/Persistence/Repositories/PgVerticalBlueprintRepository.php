<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Ports\VerticalBlueprintRepository;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use Illuminate\Database\ConnectionInterface;

final class PgVerticalBlueprintRepository implements VerticalBlueprintRepository
{
    public function register(ConnectionInterface $db, string $module, string $key, array $blueprint): void
    {
        $db->table('org.mod_records')->upsert([[
            'module_name' => $module, 'record_type' => 'blueprint', 'reference' => $key,
            'meta' => json_encode($blueprint, JSON_THROW_ON_ERROR),
        ]], ['module_name', 'record_type', 'reference'], ['meta']);
    }

    public function get(ConnectionInterface $db, string $module, string $key): array
    {
        $meta = $db->table('org.mod_records')->where([
            'module_name' => $module, 'record_type' => 'blueprint', 'reference' => $key,
        ])->value('meta') ?? throw SmartProcessesProblems::fromCode('sp_blueprint_not_found', 404);

        return json_decode($meta, true, flags: JSON_THROW_ON_ERROR);
    }
}
