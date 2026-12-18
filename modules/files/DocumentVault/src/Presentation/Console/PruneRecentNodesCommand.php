<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Console;

use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

final class PruneRecentNodesCommand extends Command
{
    protected $signature = 'files:recent:prune';
    protected $description = 'Prune one bounded batch of expired recent-node records';

    public function handle(DatabaseManager $database): int
    {
        $db = $database->connection('pgsql');
        if ($db->scalar('SELECT session_user', [], false) !== 'office_files_worker') {
            return self::FAILURE;
        }
        $count = $db->scalar('SELECT files.prune_recent_nodes_v1()', [], false);
        $this->line((string) $count);

        return self::SUCCESS;
    }
}
