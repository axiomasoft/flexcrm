<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Console;

use Illuminate\Console\Scheduling\Schedule;
use Ramsey\Uuid\Uuid;

final class FeedWorkerSchedule
{
    public static function register(Schedule $schedule): void
    {
        if (getenv('FLEXCRM_FEED_PROCESS') !== 'worker') {
            return;
        }
        $schedule->command('social:events:consume')->everyTenSeconds();
        $companies = explode(',', (string) getenv('FLEXCRM_FEED_WORKER_COMPANIES'));
        foreach (array_unique($companies) as $company) {
            if (Uuid::isValid($company)) {
                $schedule->command('social:polls:close', [$company])->everyTenSeconds();
            }
        }
    }
}
