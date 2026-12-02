<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Console;

use FlexCrm\Modules\Feed\Infrastructure\Outbox\FeedWorker;
use Illuminate\Console\Command;

final class ConsumeFeedEventsCommand extends Command
{
    protected $signature = 'social:events:consume {--worker=}';

    public function handle(FeedWorker $feed): int
    {
        $worker = $this->option('worker') ?: gethostname();
        $this->info((string) $feed->consume((string) $worker));

        return self::SUCCESS;
    }
}
