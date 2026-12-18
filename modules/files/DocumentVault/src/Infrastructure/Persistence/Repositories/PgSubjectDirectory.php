<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\WireError;
use Illuminate\Database\ConnectionInterface;
use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Files\FilesDrivePrincipal;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;

final readonly class PgSubjectDirectory implements SubjectDirectory
{
    public function __construct(private DatabaseManager $database, private Application $app) {}

    /** The signed owner command supplies assignment and epochs. Projection alone cannot issue a grant. */
    public function requireActiveRole(ConnectionInterface $db, ScopeContext $scope): void
    {
        if ($db !== $this->database->connection('pgsql') || $db->transactionLevel() !== 1
            || $scope->activeRoleSlug === null || $scope->scopeId === null
            || !$db->table('files.ref_org_users as u')
                ->join('files.ref_org_companies as c', 'c.company_id', '=', 'u.company_id')
                ->join('files.ref_acc_roles as r', 'r.company_id', '=', 'u.company_id')
                ->where('u.company_id', $scope->scopeId)->where('u.id', $scope->actorId)->where('u.is_active', true)
                ->where('r.id', $scope->activeRoleId)->where('r.slug', $scope->activeRoleSlug)->exists()) {
            throw new WireError('files_role_denied', 403, 'A current Files company role is required.');
        }
    }

    public function departments(string $company, string $user, string $activeRole): ?array
    {
        // A projected role is not an assignment. The signed, request-bound proof
        // is the only current source of user authority for this Files surface.
        $principal = $this->app->bound('request') ? $this->app->make('request')->attributes->get(FilesDrivePrincipal::class) : null;
        if (!$principal instanceof FilesDrivePrincipal || $principal->scope->scopeId !== $company
            || $principal->scope->actorId !== $user || $principal->scope->activeRoleId !== $activeRole) {
            return null;
        }
        $db = $this->database->connection('pgsql');
        $principal->assertCurrent($db);
        $rows = $db->select(<<<'SQL'
            SELECT DISTINCT departments.id
            FROM files.ref_org_users u
            JOIN files.ref_org_companies c ON c.company_id = u.company_id
            JOIN files.ref_acc_roles r ON r.company_id = u.company_id AND r.id = ? AND (?::text IS NULL OR r.slug = ?)
            LEFT JOIN LATERAL (
                SELECT ancestor.id
                FROM files.ref_org_members m
                JOIN files.ref_org_departments member ON member.company_id = m.company_id AND member.id = m.department_id
                JOIN files.ref_org_departments ancestor ON ancestor.company_id = m.company_id
                    AND ancestor.path OPERATOR(ext.@>) member.path
                WHERE m.company_id = u.company_id AND m.user_id = u.id AND m.is_active
            ) departments ON true
            WHERE u.company_id = ? AND u.id = ? AND u.is_active
            ORDER BY departments.id
            SQL, [$activeRole, $principal->scope->activeRoleSlug, $principal->scope->activeRoleSlug, $company, $user], false);

        return $rows === [] ? null : array_values(array_filter(array_map(static fn (object $row): ?string => $row->id, $rows)));
    }
}
