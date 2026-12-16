<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Repositories\TenantDriveQueries;

final readonly class AccessibleNodes
{
    public function __construct(private RoleRegistry $roles, private DatabaseOptions $tables) {}

    /**
     * @param list<Subject> $subjects
     * @return list<string>
     */
    public function listIds(Connection $db, string $company, string $drive, array $subjects, bool $driveWide, ?string $after, int $limit): array
    {
        $vault = new TenantDriveQueries($db, $company, $this->tables, 'files');
        $nodes = $vault->liveNodes($drive);
        if (! $driveWide) {
            $nodes->whereExists($this->matchingGrants($db, $vault, $subjects));
        }
        if ($after !== null) {
            $nodes->where('n.id', '>', $after);
        }

        return $nodes->orderBy('n.id')->limit($limit)->pluck('n.id')->all();
    }

    /** @param list<Subject> $subjects */
    private function matchingGrants(Connection $db, TenantDriveQueries $vault, array $subjects): Builder
    {
        $subjectRows = array_map(static fn (Subject $s): array => ['type' => $s->type, 'id' => (string) $s->id], $subjects);
        $roles = array_map(
            static fn ($role): array => ['key' => $role->key, 'version' => $role->version],
            array_filter($this->roles->all(), static fn ($role): bool => Ability::View->satisfiedBy($role->bits)),
        );

        // A single binding per set also handles large subject directories.
        $actors = $db->query()->fromRaw('jsonb_to_recordset(?::jsonb) as actor(type text, id uuid)', [
            json_encode(array_values($subjectRows), JSON_THROW_ON_ERROR),
        ]);
        $readers = $db->query()->fromRaw('jsonb_to_recordset(?::jsonb) as role(key text, version smallint)', [
            json_encode(array_values($roles), JSON_THROW_ON_ERROR),
        ]);

        return $vault->grants()->select('g.node_id')
            ->joinSub($actors, 's', static fn (JoinClause $join) => $join
                ->on('s.type', 'g.subject_type')->on('s.id', 'g.subject_id'))
            ->joinSub($readers, 'r', static fn (JoinClause $join) => $join
                ->on('r.key', 'g.role_key')->on('r.version', 'g.role_version'))
            ->join('files.v_node_ancestors as a', static fn (JoinClause $join) => $join
                ->on('a.tenant_id', 'g.tenant_id')->on('a.ancestor_id', 'g.node_id'))
            ->whereColumn('a.tenant_id', 'n.tenant_id')
            ->whereColumn('a.drive_id', 'n.drive_id')
            ->whereColumn('a.descendant_id', 'n.id')
            ->where('a.crosses_boundary', false)
            ->where(static fn (Builder $q) => $q->where('a.depth', 0)->orWhere('g.scope', 'subtree'));
    }
}
