<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Presentation\Console;

use FlexCrm\Modules\Identity\Application\Actions\DeliverPasswordResetAction;
use Illuminate\Console\Command;

final class DeliverPasswordResetsCommand extends Command
{
    protected $signature = 'identity:deliver-password-resets';
    protected $description = 'Deliver pending identity reset links and prune expired jobs';

    public function handle(DeliverPasswordResetAction $resets): int
    {
        $resets->pruneExpired();
        for ($processed = 0; $processed < 100 && $resets->execute(); ++$processed) {
            // Limit each scheduled invocation.
        }

        return self::SUCCESS;
    }
}
