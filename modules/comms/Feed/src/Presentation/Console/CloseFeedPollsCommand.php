<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Console;

use FlexCrm\Modules\Feed\Infrastructure\Outbox\FeedWorker;
use Illuminate\Console\Command;

final class CloseFeedPollsCommand extends Command
{
    protected $signature = 'social:polls:close {company}';

    public function handle(FeedWorker $feed): int
    {
        $this->info((string) $feed->closePolls((string) $this->argument('company')));

        return self::SUCCESS;
    }
}
