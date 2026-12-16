<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Presentation\Console;

use FlexCrm\Modules\Identity\Application\Actions\DeliverRegistrationAction;
use Illuminate\Console\Command;

final class DeliverRegistrationsCommand extends Command
{
    protected $signature = 'identity:deliver-registrations';
    protected $description = 'Deliver pending registration links and prune expired challenges';

    public function handle(DeliverRegistrationAction $registrations): int
    {
        $registrations->pruneExpired();
        for ($processed = 0; $processed < 100 && $registrations->execute(); ++$processed) {
            // Limit each scheduled invocation.
        }

        return self::SUCCESS;
    }
}
