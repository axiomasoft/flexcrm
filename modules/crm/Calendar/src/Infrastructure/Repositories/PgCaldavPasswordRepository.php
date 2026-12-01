<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Calendar\Contracts\CaldavPasswordStore;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final class PgCaldavPasswordRepository implements CaldavPasswordStore
{
    public function hash(Connection $db, ScopeContext $scope): ?string
    {
        if ($scope->activeRoleId === null || $scope->actorId === null || $scope->scopeId === null) {
            return null;
        }

        return $this->credential($db, $scope)->where('caldav_active_role_id', $scope->activeRoleId)
            ->value('caldav_password_hash');
    }

    public function replace(Connection $db, ScopeContext $scope, string $hash): bool
    {
        if ($scope->activeRoleId === null || $scope->actorId === null || $scope->scopeId === null) {
            return false;
        }

        return $this->credential($db, $scope)->update([
            'caldav_active_role_id' => $scope->activeRoleId, 'caldav_password_hash' => $hash,
        ]) === 1;
    }

    private function credential(Connection $db, ScopeContext $scope): Builder
    {
        return $db->table('office_ops.cal_calendars')->useWritePdo()->where([
            'company_id' => $scope->scopeId, 'owner_user_id' => $scope->actorId, 'is_default' => true, 'kind' => 'personal',
        ]);
    }
}
