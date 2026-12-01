<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Console;

use FlexCrm\Modules\Audit\Application\Actions\VerifyAuditHistoryAction;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditProcessScope;
use Illuminate\Console\Command;

final class VerifyAuditMerkleCommand extends Command
{
    protected $signature = 'audit:merkle:verify {event?}';

    public function handle(AuditProcessScope $context, VerifyAuditHistoryAction $verify): int
    {
        $count = $verify->handle($context->resolve(), $this->argument('event'));
        $this->info("Verified {$count} audit records.");

        return self::SUCCESS;
    }
}
