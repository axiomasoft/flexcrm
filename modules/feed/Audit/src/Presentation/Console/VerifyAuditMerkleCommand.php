<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Console;

use FlexCrm\Modules\Audit\Application\Actions\VerifyAuditHistoryAction;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use Illuminate\Console\Command;

final class VerifyAuditMerkleCommand extends Command
{
    protected $signature = 'audit:merkle:verify {event?}';

    public function handle(CellProcessScope $context, VerifyAuditHistoryAction $verify): int
    {
        $result = $verify->handle($context->resolve(), $this->argument('event'));
        $this->info("Verified {$result['verified']} audit records.");
        $this->info("Unsealed audit records: {$result['unsealed']}.");

        return $result['verified'] > 0 ? self::SUCCESS : self::FAILURE;
    }
}
