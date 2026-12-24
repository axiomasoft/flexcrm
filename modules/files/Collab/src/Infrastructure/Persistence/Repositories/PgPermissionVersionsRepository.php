<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\Collab\Contracts\PermissionVersionReader;
use FlexCrm\Modules\Collab\Domain\Revocation\FourVector;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionChanged;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionVersionsRepository;
use Illuminate\Database\ConnectionInterface;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class PgPermissionVersionsRepository implements PermissionVersionsRepository, PermissionVersionReader
{
    public function bump(ConnectionInterface $db, string $company, PermissionScope $scope, bool $waitForFence = true): PermissionChanged
    {
        $this->requireTransaction($db);
        $row = $db->selectOne('SELECT files.collab_bump_permission(?::uuid, ?::varchar, ?::boolean) AS version', [$company, $scope->key(), $waitForFence ? 'true' : 'false'], false);

        return new PermissionChanged($company, $scope, (int) $row->version);
    }

    public function lockForWrite(ConnectionInterface $db, string $company, array $scopes): void
    {
        $this->requireTransaction($db);
        $db->statement("SET LOCAL transaction_timeout = '4s'");
        foreach ($scopes as $scope) {
            $locked = $db->selectOne(<<<'SQL'
                SELECT pg_catalog.pg_try_advisory_xact_lock_shared(pg_catalog.hashtextextended(?, 0)) AS acquired
                SQL, ['files:collab:'.$company.':'.$scope->key()], false);
            if (!in_array($locked?->acquired, [true, 't', 1, '1'], true)) {
                throw new ServiceUnavailableHttpException(1, 'Collaboration permissions are changing.');
            }
        }
    }

    public function forNode(ConnectionInterface $db, string $company, string $drive, string $node, string $user): array
    {
        return $this->current($db, $company, PermissionScope::forVector('drive', $drive),
            PermissionScope::forVector('node', $node), PermissionScope::forVector('subject', $user, 'org_user'))->toArray();
    }

    public function current(
        ConnectionInterface $db,
        string $company,
        PermissionScope $drive,
        PermissionScope $node,
        PermissionScope $subject,
    ): FourVector {
        $this->requireTransaction($db);
        $keys = [$drive->key(), $node->key(), $subject->key(), 'global'];
        $rows = $db->table('files.v_collaboration_permission_versions')->useWritePdo()
            ->where('tenant_id', $company)->whereIn('scope_key', $keys)->pluck('version', 'scope_key');

        return new FourVector(...array_map(static fn (string $key): int => (int) ($rows[$key] ?? 0), $keys));
    }

    public function pending(ConnectionInterface $db, ?string $company = null): array
    {
        if ($company === null) {
            $rows = $db->select('SELECT * FROM files.collab_pending_permissions()', [], false);
        } else {
            $this->requireTransaction($db);
            $rows = $db->table('files.v_collaboration_permission_versions')->useWritePdo()
                ->where('tenant_id', $company)->whereColumn('published_version', '<', 'version')
                ->whereRaw('changed_in = pg_catalog.pg_current_xact_id_if_assigned()')
                ->orderBy('scope_key')->get()->all();
        }

        return array_map(static fn (object $row): PermissionChanged => new PermissionChanged(
            $row->tenant_id,
            PermissionScope::fromKey($row->scope_key),
            (int) $row->version,
        ), $rows);
    }

    public function acknowledge(ConnectionInterface $db, PermissionChanged $change): void
    {
        $db->selectOne('SELECT files.collab_ack_permission(?::uuid, ?::varchar, ?::bigint)', [
            $change->company, $change->scope->key(), $change->version,
        ], false);
    }

    private function requireTransaction(ConnectionInterface $db): void
    {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('Collaboration permission access requires a verified PostgreSQL transaction.');
        }
    }
}
