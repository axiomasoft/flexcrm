<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Vaulter;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Collab\Application\Revocation\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\Collab\Domain\Revocation\StalePermissionVersion;
use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class RoomSubjectDirectory implements SubjectDirectory
{
    public function __construct(private SubjectDirectory $inner, private Application $app) {}

    public function departments(string $company, string $user, string $activeRole): ?array
    {
        $room = $this->app->bound('request')
            ? $this->app->make('request')->attributes->get(FilesRoomCredential::class)
            : null;
        if (!$room instanceof FilesRoomCredential) {
            return $this->inner->departments($company, $user, $activeRole);
        }
        if ($room->scope->scopeId !== $company
            || $room->scope->actorId !== $user
            || $room->scope->activeRoleId !== $activeRole) {
            return null;
        }
        $db = $this->app->make(DatabaseManager::class)->connection('pgsql');
        try {
            if (!$this->app->make(TenantSqlGuard::class)->context($db)
                ->matchesTransactionIdentity(OfficeFilesTransactionContext::forCompany($room->scope))) {
                return null;
            }
            $this->app->make(FourVectorPermissionVersionService::class)->assertCurrent(
                $db, $company, $room->call->ref->driveId, $room->call->ref->nodeId,
                $user, 'org_user', $room->version,
            );
        } catch (LogicException|StalePermissionVersion) {
            return null;
        }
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
            SQL, [$activeRole, $room->scope->activeRoleSlug, $room->scope->activeRoleSlug, $company, $user], false);

        return $rows === [] ? null : array_values(array_filter(array_map(static fn (object $row): ?string => $row->id, $rows)));
    }
}
