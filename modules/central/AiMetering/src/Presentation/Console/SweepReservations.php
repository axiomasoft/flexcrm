<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Presentation\Console;

use FlexCrm\Modules\AiMetering\Application\Actions\SweepReservationsAction;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;

final class SweepReservations extends Command
{
    protected $signature = 'ai-metering:sweep-reservations {--limit=100}';
    protected $description = 'Expire unused AI credit holds and flag expired dispatches for reconciliation';

    public function handle(SweepReservationsAction $sweep, Repository $config): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($limit === false || $config->get('database.connections.central.username') !== 'cp_worker') {
            $this->error('AI reservation sweeps require cp_worker and a limit between 1 and 1000.');

            return self::FAILURE;
        }
        $this->info('Processed reservations: '.$sweep->execute($limit));

        return self::SUCCESS;
    }
}
