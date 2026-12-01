<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Repositories;

use FlexCrm\Modules\AccessControl\Contracts\DynamicPermissionRegistrarPort;
use FlexCrm\Modules\AccessControl\Domain\PermissionKeyValidator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use LogicException;

final class PgDynamicPermissionRegistrar implements DynamicPermissionRegistrarPort
{
    public function register(ConnectionInterface $db, string $accountId, array $keys): void
    {
        if ($db->transactionLevel() === 0) {
            throw new LogicException('Permission registration requires the entity transaction.');
        }
        foreach ($keys as $key) {
            PermissionKeyValidator::assertValid($key);
        }

        $now = $db->raw("pg_catalog.timezone('UTC', pg_catalog.clock_timestamp())");
        // Take the catalog lock before writing its rows, in the same order as AzGuard.
        $state = $db->table('access.azg_panel_state')->where('panel', 'crm');
        if ($state->lock('FOR UPDATE NOWAIT')->first() === null) {
            $db->table('access.azg_panel_state')->insertOrIgnore([
                'panel' => 'crm', 'incarnation' => strtolower((string) Str::ulid()), 'updated_at' => $now,
            ]);
        }
        $tenant = ['panel' => 'crm', 'tenant_key' => 'account:'.$accountId, 'tenant_type' => 'account', 'tenant_id' => $accountId];
        $inserted = $db->table('access.azg_permissions')->insertOrIgnore(array_map(
            static fn (string $key): array => $tenant + ['name' => $key, 'created_at' => $now, 'updated_at' => $now],
            $keys,
        ));
        if ($inserted > 0) {
            $state->incrementEach(['version' => 1, 'epoch' => 1], ['updated_at' => $now]);
        }
    }
}
