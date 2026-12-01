<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Console;

use FlexCrm\Modules\Audit\Application\Services\AuditMerkleSealer;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditProcessScope;
use Illuminate\Console\Command;

final class SealAuditMerkleCommand extends Command
{
    protected $signature = 'audit:merkle:seal';

    public function handle(AuditProcessScope $context, AuditMerkleSealer $sealer): int
    {
        $scope = $context->resolve();
        $until = hrtime(true) + 50_000_000_000;
        $sealed = 0;
        while (hrtime(true) < $until && $sealer->seal($scope)) {
            $sealed++;
        }
        $this->info("Sealed {$sealed} audit batches.");

        return self::SUCCESS;
    }
}
