<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Presentation\Console;

use FlexCrm\Modules\Notifications\Infrastructure\Outbox\CommsEventWorker;
use Illuminate\Console\Command;

/** Artisan command running the fenced Comms domain outbox consumer. */
final class ConsumeCommsEventsCommand extends Command
{
    protected $signature = 'social:events:consume {--worker=}';

    public function handle(CommsEventWorker $consumer): int
    {
        $worker = (string) ($this->option('worker') ?: gethostname());
        $this->info((string) $consumer->handle($worker));

        return self::SUCCESS;
    }
}
