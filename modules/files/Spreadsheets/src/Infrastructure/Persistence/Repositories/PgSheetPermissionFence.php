<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetPermissionFence;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetScope;
use Illuminate\Database\Connection;

final readonly class PgSheetPermissionFence implements SheetPermissionFence
{
    public function __construct(private SheetTenantTransactions $transactions) {}

    /** @param array{global:int,drive:int,node:int,subject:int} $expected */
    public function assertCurrent(SheetScope $scope, SheetTarget $target, array $expected): void
    {
        $scopeContext = FilesSheetScope::context($scope);
        $this->transactions->run($scopeContext, function (Connection $db) use ($scope, $target, $expected): void {
            $keys = [
                'global' => 'global',
                'drive' => 'drive:'.$target->driveId(),
                'node' => 'node:'.strtolower($target->nodeId()),
                'subject' => 'subject:'.$target->actorType().':'.$scope->actorId(),
            ];
            foreach ($keys as $key) {
                $acquired = $db->scalar(
                    'SELECT pg_catalog.pg_try_advisory_xact_lock_shared(pg_catalog.hashtextextended(?, 0))',
                    ['files:collab:'.$scope->tenantId().':'.$key],
                    false,
                );
                if ($acquired !== true) {
                    throw SpreadsheetsProblems::fromCode('permission_fence_busy', 503);
                }
            }
            $rows = $db->select(
                'SELECT scope_key, version FROM files.v_collaboration_permission_versions WHERE tenant_id = ? AND scope_key IN (?, ?, ?, ?)',
                [$scope->tenantId(), ...array_values($keys)],
                false,
            );
            $versions = [];
            foreach ($rows as $row) {
                $versions[$row->scope_key] = (int) $row->version;
            }
            foreach ($keys as $coordinate => $key) {
                if ($expected[$coordinate] !== ($versions[$key] ?? 0)) {
                    throw SpreadsheetsProblems::fromCode(SpreadsheetsProblems::STALE_PERMISSION_VERSION, 409);
                }
            }
        });
    }
}
