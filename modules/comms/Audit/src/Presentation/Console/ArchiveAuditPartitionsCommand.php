<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Console;

use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexCrm\Modules\Audit\Application\Actions\ArchiveExpiredAuditPartitionJob;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditProcessScope;
use Illuminate\Console\Command;
use RuntimeException;

final class ArchiveAuditPartitionsCommand extends Command
{
    protected $signature = 'audit:partitions:archive-expired';

    public function handle(AuditProcessScope $context, ArchiveExpiredAuditPartitionJob $archive, TariffGatePort $tariffs): int
    {
        $scope = $context->resolve();
        $days = $tariffs->limitFor($scope->accountId, 'audit.retention_days');
        if (!in_array($days, ['90', '365', '1825'], true)) {
            throw new RuntimeException('An explicit audit.retention_days tariff is required.');
        }
        $count = $archive->handle($scope, (int) $days);
        $this->info("Archived {$count} audit partitions.");

        return self::SUCCESS;
    }
}
