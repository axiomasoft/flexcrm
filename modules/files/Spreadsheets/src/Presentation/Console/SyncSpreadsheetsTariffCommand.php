<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Presentation\Console;

use FlexCrm\Modules\Collab\Application\Revocation\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionChanged;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\CollaborationTariffRevocations;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SignedSheetEntitlements;
use Illuminate\Console\Command;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use JsonException;

final class SyncSpreadsheetsTariffCommand extends Command
{
    protected $signature = 'files:sheets:reconcile-tariff {--listen : Listen for Central policy epoch events}';

    protected $description = 'Revoke Sheet room credentials when the Sheets tariff is disabled';

    public function handle(
        DatabaseManager $database,
        SignedSheetEntitlements $entitlements,
        FourVectorPermissionVersionService $versions,
        Factory $redis,
    ): int {
        $db = $database->connection('pgsql');
        if ($db->getConfig('username') !== 'office_files_worker' || $db->transactionLevel() !== 0) {
            $this->error('Sheets tariff reconciliation requires an idle Files worker connection.');

            return self::FAILURE;
        }

        $revoke = static function (string $account) use ($db, $entitlements, $versions): void {
            $decision = $entitlements->current($account);
            if ($decision === null || $decision['allowed']) {
                return;
            }
            $changes = $db->transaction(static fn (Connection $tx): array => $tx->select(
                'SELECT * FROM files.collab_apply_tariff_epoch(?::uuid, ?::bigint)',
                [$account, $decision['epoch']],
                false,
            ));
            $versions->deliverCommitted($db, array_map(static fn (object $row): PermissionChanged => new PermissionChanged(
                $row->company_id,
                PermissionScope::forVector('global'),
                (int) $row->permission_version,
            ), $changes));
        };

        foreach ($db->select('SELECT files.collab_tariff_accounts() AS account_id', [], false) as $row) {
            $revoke($row->account_id);
        }

        if ($this->option('listen')) {
            $versions->reconcile($db);
            $redis->connection('collab_policy_events')->subscribe(
                [CollaborationTariffRevocations::CHANNEL],
                static function (string $payload) use ($revoke): void {
                    try {
                        $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
                    } catch (JsonException) {
                        return;
                    }
                    $account = $event['account_id'] ?? null;
                    if (PermissionScope::isUuid($account)) {
                        $revoke($account);
                    }
                },
            );

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
