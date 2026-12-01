<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\Acl\AccessibleNodeRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Connection;
use Vaulter\Drive\Access\PermissionDriverManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Models\Drive;

final readonly class PgAccessibleNodeRepository implements AccessibleNodeRepository
{
    public function __construct(
        private AclReadConnection $connections,
        private OfficeFilesTransactionContext $transaction,
        private PermissionDriverManager $drivers,
        private RoleRegistry $roles,
    ) {}

    public function listIds(ScopeContext $scope, Authorizable $actor, string $drive, ?string $after, int $limit): array
    {
        try {
            return $this->transaction->run($this->connections->forActor($scope->scopeId, $scope->actorId), $scope, function (Connection $db) use ($scope, $actor, $drive, $after, $limit): array {
                $storage = Drive::on($db->getName())->useWritePdo()->where('tenant_id', $scope->scopeId)->whereKey($drive)->first();
                if ($storage === null) {
                    return [];
                }
                $access = AccessScope::forDrive($storage);
                $driver = $this->drivers->forProfile($storage->profile);
                $subjects = $this->drivers->subjectsFor($driver, $actor, $access);
                $driveWide = false;
                foreach ($subjects as $subject) {
                    $decision = $driver->resolve($subject, $actor, $access);
                    if ($decision !== null && !$decision->isExpired() && Ability::View->satisfiedBy($decision->effectiveBits())) {
                        $driveWide = true;
                        break;
                    }
                }

                return $this->query($db, $scope->scopeId, $drive, $subjects, $driveWide, $after, $limit);
            });
        } catch (AuthorizationException) {
            return [];
        }
    }

    /** @param list<Subject> $subjects @return list<string> */
    private function query(Connection $db, string $company, string $drive, array $subjects, bool $driveWide, ?string $after, int $limit): array
    {
        $subjectRows = array_map(static fn (Subject $s): array => ['type' => $s->type, 'id' => (string) $s->id], $subjects);
        $roles = array_map(
            static fn ($role): array => ['key' => $role->key, 'version' => $role->version],
            array_filter($this->roles->all(), static fn ($role): bool => Ability::View->satisfiedBy($role->bits)),
        );

        $rows = $db->select(<<<'SQL'
            WITH subjects AS (
                SELECT * FROM jsonb_to_recordset(CAST(? AS jsonb)) AS s(type text, id uuid)
            ), view_roles AS (
                SELECT * FROM jsonb_to_recordset(CAST(? AS jsonb)) AS r(key text, version smallint)
            )
            SELECT n.id FROM files.v_nodes n
            WHERE n.tenant_id = ? AND n.drive_id = ? AND n.trashed_at IS NULL
              AND (CAST(? AS uuid) IS NULL OR n.id > CAST(? AS uuid))
              AND (CAST(? AS boolean) OR EXISTS (
                  SELECT 1 FROM files.v_node_ancestors a
                  JOIN files.v_node_grants g ON (g.tenant_id, g.node_id) = (a.tenant_id, a.ancestor_id)
                  JOIN subjects s ON (s.type, s.id) = (g.subject_type, g.subject_id)
                  JOIN view_roles r ON (r.key, r.version) = (g.role_key, g.role_version)
                  WHERE (a.tenant_id, a.drive_id, a.descendant_id) = (n.tenant_id, n.drive_id, n.id)
                    AND NOT a.crosses_boundary
                    AND (a.depth = 0 OR g.scope = 'subtree')
                    AND (g.expires_at IS NULL OR g.expires_at > statement_timestamp())
              ))
            ORDER BY n.id LIMIT ?
            SQL, [json_encode($subjectRows, JSON_THROW_ON_ERROR), json_encode(array_values($roles), JSON_THROW_ON_ERROR),
            $company, $drive, $after, $after, $driveWide ? 'true' : 'false', $limit], false);

        return array_map(static fn (object $row): string => $row->id, $rows);
    }
}
