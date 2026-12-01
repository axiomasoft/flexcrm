<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Hierarchy\LtreePathCodec;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\Acl\OrgProjectionRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final readonly class PgOrgProjectionRepository implements OrgProjectionRepository
{
    public function __construct(private DatabaseManager $database, private OfficeFilesTransactionContext $transaction) {}

    public function apply(ScopeContext $scope, EventEnvelope $event, ?string $roleSlug = null): void
    {
        $db = $this->database->connection('pgsql');
        if ($db->getConfig('username') !== 'office_files_worker') {
            throw new LogicException('Organization projection writes require the Files worker.');
        }

        $p = $event->payload;
        $company = $scope->scopeId;
        $time = $event->occurredAt->format('Y-m-d H:i:s.uP');
        $this->transaction->run($db, $scope, function (Connection $db) use ($event, $p, $company, $time, $roleSlug): void {
            match ($event->eventType) {
                'org.company.created', 'org.company.updated' => $this->put($db, 'ref_org_companies',
                    ['company_id' => $company, 'id' => $company], ['synced_at' => $time]),
                'org.company.archived' => $this->scope($db, 'ref_org_companies', $company)->where('id', $company)
                    ->where('synced_at', '<=', $time)->delete(),
                'org.user.activated', 'org.user.deactivated' => $this->put($db, 'ref_org_users',
                    ['company_id' => $company, 'id' => self::id($p, 'user_id')],
                    ['synced_at' => $time, 'is_active' => $event->eventType === 'org.user.activated']),
                'org.department.created' => $this->put($db, 'ref_org_departments',
                    ['company_id' => $company, 'id' => self::id($p, 'department_id')],
                    ['synced_at' => $time, 'path' => LtreePathCodec::validatePath($p['path'])]),
                'org.department.moved' => $this->moveDepartment($db, $company, $time, $p),
                'org.department.archived' => $this->scope($db, 'ref_org_departments', $company)
                    ->where('id', self::id($p, 'department_id'))->where('synced_at', '<=', $time)->delete(),
                'org.department_member.added', 'org.department_member.role_changed', 'org.department_member.removed' =>
                    $this->member($db, $company, $time, $p, $event->eventType !== 'org.department_member.removed'),
                'access.role.created', 'access.role.updated' => $this->put($db, 'ref_acc_roles',
                    ['company_id' => $company, 'id' => self::id($p, 'role_id')],
                    ['synced_at' => $time, 'slug' => self::slug($roleSlug)]),
                'access.role.archived' => $this->scope($db, 'ref_acc_roles', $company)->where('id', self::id($p, 'role_id'))
                    ->where('synced_at', '<=', $time)->delete(),
                default => throw new InvalidArgumentException('Unsupported Files projection event.'),
            };
        });
    }

    private function put(Connection $db, string $table, array $key, array $values): void
    {
        $row = $key + $values;
        $columns = implode(', ', array_keys($row));
        $keys = implode(', ', array_keys($key));
        $params = implode(', ', array_fill(0, count($row), '?'));
        $changes = implode(', ', array_map(static fn (string $key): string => "$key = EXCLUDED.$key", array_keys($values)));
        $db->statement("INSERT INTO files.$table ($columns) VALUES ($params) ON CONFLICT ($keys) DO UPDATE SET $changes
            WHERE $table.synced_at <= EXCLUDED.synced_at", array_values($row));
    }

    private function scope(Connection $db, string $table, string $company): Builder
    {
        return $db->table('files.'.$table)->where('company_id', $company);
    }

    private function moveDepartment(Connection $db, string $company, string $time, array $payload): void
    {
        $old = LtreePathCodec::validatePath($payload['old_path']);
        $new = LtreePathCodec::validatePath($payload['new_path']);
        $db->statement(<<<'SQL'
            WITH paths AS (SELECT CAST(? AS ext.ltree) AS old_path, CAST(? AS ext.ltree) AS new_path)
            UPDATE files.ref_org_departments AS department
            SET path = CASE WHEN department.path OPERATOR(ext.=) paths.old_path THEN paths.new_path
                            ELSE paths.new_path OPERATOR(ext.||) ext.subpath(department.path, ext.nlevel(paths.old_path)) END,
                synced_at = ?
            FROM paths
            WHERE company_id = ? AND synced_at <= ? AND department.path OPERATOR(ext.<@) paths.old_path
            SQL, [$old, $new, $time, $company, $time]);
    }

    private function member(Connection $db, string $company, string $time, array $payload, bool $isActive): void
    {
        $role = $isActive ? $payload['role'] : 'member';
        $primary = $isActive ? $payload['is_primary'] : false;
        if (!in_array($role, ['member', 'head', 'deputy'], true) || !is_bool($primary)) {
            throw new InvalidArgumentException('Invalid department member projection.');
        }
        $this->put($db, 'ref_org_members',
            ['company_id' => $company, 'user_id' => self::id($payload, 'user_id'), 'department_id' => self::id($payload, 'department_id')],
            ['synced_at' => $time, 'member_role' => $role, 'is_primary' => $primary, 'is_active' => $isActive]);
    }

    private static function id(array $payload, string $key): string
    {
        $id = $payload[$key] ?? null;
        if (!is_string($id) || !Str::isUuid($id)) {
            throw new InvalidArgumentException('Invalid organization projection identity.');
        }

        return $id;
    }

    private static function slug(?string $slug): string
    {
        if ($slug === null || preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $slug) !== 1) {
            throw new InvalidArgumentException('Role projection requires a verified role slug.');
        }

        return $slug;
    }
}
