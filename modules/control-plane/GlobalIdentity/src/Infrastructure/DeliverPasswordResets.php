<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use Illuminate\Console\Command;

final class DeliverPasswordResets extends Command
{
    protected $signature = 'identity:deliver-password-resets';
    protected $description = 'Deliver pending identity reset links and prune expired jobs';

    public function handle(PasswordResets $resets): int
    {
        $resets->pruneExpired();
        for ($processed = 0; $processed < 100 && $resets->deliverNext(); ++$processed) {
            // Limit each scheduled invocation.
        }

        return self::SUCCESS;
    }
}
