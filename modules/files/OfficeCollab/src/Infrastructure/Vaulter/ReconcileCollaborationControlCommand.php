<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use FlexCrm\Modules\OfficeCollab\Application\Revocation\Services\FourVectorPermissionVersionService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Database\DatabaseManager;

final class ReconcileCollaborationControlCommand extends Command
{
    protected $signature = 'files:collaboration:reconcile-control {--listen : Listen for Central policy epoch events}';

    protected $description = 'Deliver pending collaboration permission updates';

    public function handle(
        DatabaseManager $database,
        FourVectorPermissionVersionService $versions,
        CollaborationTariffRevocations $tariffs,
        Factory $redis,
    ): int {
        $db = $database->connection('pgsql');
        if ($db->getConfig('username') !== 'office_files_worker') {
            $this->error('Collaboration reconciliation requires the Files worker role.');
            return self::FAILURE;
        }
        $this->line((string) $versions->reconcile($db));
        $tariffs->reconcile($db);
        if ($this->option('listen')) {
            $redis->connection('collab_policy_events')->subscribe(
                [CollaborationTariffRevocations::CHANNEL],
                static fn (string $payload) => $tariffs->onPolicyEpoch($db, $payload),
            );

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
