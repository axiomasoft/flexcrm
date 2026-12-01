<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use FlexCrm\Modules\OfficeCollab\Application\Revocation\Services\FourVectorPermissionVersionService;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

final class ReconcileCollaborationControlCommand extends Command
{
    protected $signature = 'files:collaboration:reconcile-control';

    protected $description = 'Deliver pending collaboration permission updates';

    public function handle(DatabaseManager $database, FourVectorPermissionVersionService $versions): int
    {
        $db = $database->connection('pgsql');
        if ($db->getConfig('username') !== 'office_files_worker') {
            $this->error('Collaboration reconciliation requires the Files worker role.');
            return self::FAILURE;
        }
        $this->line((string) $versions->reconcile($db));

        return self::SUCCESS;
    }
}
