<?php

declare(strict_types=1);

namespace App\Console\Commands;

use FlexChassis\Runtime\PostgresIdentity;
use FlexCrm\Files\Operations\FilesOwnerAdmission;
use Illuminate\Console\Command;
use Throwable;

final class ConsumeFilesOwnerOperations extends Command
{
    protected $signature = 'files:owner:consume {--once}';
    protected $description = 'Deliver a signed owner command to the verified Files worker';

    public function handle(FilesOwnerAdmission $commands): int
    {
        $db = $this->laravel->make('db')->connection('pgsql');
        PostgresIdentity::verify($db->getPdo(), $db->getDatabaseName(), 'office_files_worker', restricted: true);
        do {
            try {
                $commands->consume();
            } catch (Throwable) {
                // No request payload or exception containing transport data goes to a log.
                $this->error('Files owner delivery unavailable. Retry from the originating intent.');

                return self::FAILURE;
            } finally {
                $this->laravel->forgetScopedInstances();
            }
        } while (!$this->option('once'));

        return self::SUCCESS;
    }
}
