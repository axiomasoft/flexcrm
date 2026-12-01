<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Console;

use FlexCrm\Modules\Audit\Application\Ports\AuditPartitions;
use Illuminate\Console\Command;

final class EnsureAuditPartitionsCommand extends Command
{
    protected $signature = 'audit:partitions:ensure';

    public function handle(AuditPartitions $partitions): int
    {
        $partitions->ensure();

        return self::SUCCESS;
    }
}
