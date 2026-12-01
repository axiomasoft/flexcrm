<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\VerticalHost\Domain\VerticalLifecyclePhase;
use FlexCrm\Modules\VerticalHost\Domain\ZeroRuntimeDdlGuard;
use Illuminate\Database\Query\Builder;

final readonly class VerticalLifecycleStore
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function phase(string $module): VerticalLifecyclePhase
    {
        $row = $this->modules($module)->first(['state', 'meta']);
        if ($row === null) {
            return VerticalLifecyclePhase::NotInstalled;
        }

        $meta = json_decode((string) $row->meta, true, flags: JSON_THROW_ON_ERROR);
        if (isset($meta['lifecycle_phase'])) {
            return VerticalLifecyclePhase::from($meta['lifecycle_phase']);
        }

        return match ($row->state) {
            'enabled' => VerticalLifecyclePhase::Enabled,
            'purged' => VerticalLifecyclePhase::Purged,
            default => VerticalLifecyclePhase::DisabledReadonly,
        };
    }

    public function run(callable $work): mixed
    {
        return $this->database->run($work);
    }

    public function lock(string $module): void
    {
        // Acquire the same locks as Packman without waiting for a concurrent command.
        $db = $this->database->connection();
        foreach ([config('modules.lock_key', 'modules:lifecycle-graph'), $module] as $key) {
            $row = $db->selectOne('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtext(?)) AS acquired', [$key], false);
            if (!in_array($row->acquired ?? null, [true, 1, '1', 't'], true)) {
                throw new WireError('vertical_transitioning', 503, 'A vertical lifecycle transition is in progress.');
            }
        }
    }

    public function setPhase(string $module, VerticalLifecyclePhase $phase): void
    {
        $this->database->connection()->update(
            "UPDATE org.mod_modules SET meta = pg_catalog.jsonb_set(meta, '{lifecycle_phase}', pg_catalog.to_jsonb(CAST(? AS text))) WHERE name = ?",
            [$phase->value, $module],
        );
    }

    public function assertLogicalClaims(string $module): void
    {
        $types = $this->database->connection()->table('org.mod_records')->where('module_name', $module)
            ->distinct()->pluck('record_type');
        ZeroRuntimeDdlGuard::assertLogicalClaims($types);
    }

    public function clearClaims(string $module): void
    {
        $records = $this->database->connection()->table('org.mod_records')->where('module_name', $module);
        do {
            $batch = (clone $records)->orderByDesc('seq')->limit(500)->pluck('seq');
            foreach ($batch as $seq) {
                (clone $records)->where('seq', $seq)->delete();
            }
        } while ($batch->count() === 500);
    }

    private function modules(string $module): Builder
    {
        return $this->database->connection()->table('org.mod_modules')->where('name', $module)->useWritePdo();
    }
}
