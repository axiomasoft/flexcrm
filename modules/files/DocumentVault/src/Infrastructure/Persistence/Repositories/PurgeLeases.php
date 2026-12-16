<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries\PurgeCandidates;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Drive\Repositories\TenantDriveQueries;

final readonly class PurgeLeases
{
    public function __construct(private DatabaseManager $database, private DatabaseOptions $tables) {}

    public function claim(
        DateTimeImmutable $now,
        string $pitrOldestRecoverableLsn,
        int $limit = 100,
        ?string $accountId = null,
    ): array {
        $trimmedLsn = trim($pitrOldestRecoverableLsn);
        if (preg_match('/\A[0-9a-fA-F]{1,8}\/[0-9a-fA-F]{1,8}\z/', $trimmedLsn) !== 1) {
            return [];
        }

        $remaining = max(1, $limit);
        $nowIso = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
        $db = $this->database->connection('pgsql');

        $tenants = $db->select(
            'SELECT account_id::text AS account_id, company_id::text AS company_id FROM files.list_pitr_pending_tenants_v1(?::uuid)',
            [$accountId],
            false,
        );

        $claimed = [];
        foreach ($tenants as $tenant) {
            if ($remaining <= 0) {
                break;
            }

            $tenantAccountId = (string) $tenant->account_id;
            $tenantCompanyId = (string) $tenant->company_id;

            $rows = (new ComplianceTransaction($this->database))->run(
                $tenantAccountId,
                $tenantCompanyId,
                function (Connection $tx) use ($tenantAccountId, $tenantCompanyId, $trimmedLsn, $nowIso, $remaining): array {
                    $vault = new TenantDriveQueries($tx, $tenantCompanyId, $this->tables, 'files');
                    $selected = (new PurgeCandidates($tx, $vault))->lock($tenantAccountId, $trimmedLsn, $nowIso, $remaining);
                    if ($selected === []) {
                        return [];
                    }

                    $leaseToken = (string) Str::uuid7();
                    $itemIds = array_values(array_unique(array_map(static fn (object $r): string => (string) $r->item_id, $selected)));
                    $jobIds = array_values(array_unique(array_map(static fn (object $r): string => (string) $r->erasure_job_id, $selected)));

                    $rows = new ErasureJobRows($tx, $tenantAccountId);
                    $rows->items()->whereIn('id', $itemIds)->update([
                        'state' => 's3_purging',
                        'claim_lease_token' => $leaseToken,
                        'claimed_until' => $tx->raw("pg_catalog.clock_timestamp() + interval '5 minutes'"),
                    ]);
                    $rows->jobs()->whereIn('id', $jobIds)->where('state', 'awaiting_pitr_horizon')
                        ->update(['state' => 's3_purging']);

                    $out = [];
                    foreach ($selected as $row) {
                        $arr = (array) $row;
                        $arr['claim_lease_token'] = $leaseToken;
                        $out[] = $arr;
                    }

                    return $out;
                },
            );

            foreach ($rows as $row) {
                $claimed[] = $row;
            }
            $remaining -= count(array_unique(array_column($rows, 'item_id')));
        }

        return $claimed;
    }

    public static function finish(
        Connection $tx,
        string $accountId,
        string $itemId,
        ?string $token,
        ?DateTimeImmutable $purgedAt,
    ): void {
        $items = (new ErasureJobRows($tx, $accountId))->items()->where('id', $itemId);
        if ($token !== null || $purgedAt === null) {
            $items->where('state', 's3_purging');
        }
        if ($token !== null) {
            $items->where('claim_lease_token', $token);
        }

        $changes = ['claim_lease_token' => null, 'claimed_until' => null];
        if ($purgedAt !== null) {
            $changes['state'] = 's3_purged';
            $changes['purged_at'] = $purgedAt->format('Y-m-d H:i:s.uP');
        } else {
            $changes['state'] = 'dek_shredded';
        }
        $affected = $items->update($changes);
        if ($purgedAt !== null && $token !== null && $affected !== 1) {
            throw DocumentVaultProblems::fromCode('erasure_lease_lost', 409,
                detail: 'Worker claim lease token mismatch or expired while marking S3 purge.');
        }
    }
}
