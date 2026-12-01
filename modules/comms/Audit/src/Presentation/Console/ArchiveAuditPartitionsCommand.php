<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Console;

use FlexCrm\Modules\Audit\Application\Actions\ArchiveExpiredAuditPartitionJob;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditProcessScope;
use Illuminate\Console\Command;
use RuntimeException;

final class ArchiveAuditPartitionsCommand extends Command
{
    protected $signature = 'audit:partitions:archive-expired {--retention-days=}';

    public function handle(AuditProcessScope $context, ArchiveExpiredAuditPartitionJob $archive): int
    {
        $days = $this->option('retention-days') ?? getenv('AUDIT_RETENTION_DAYS');
        if (!in_array($days, ['90', '365', '1825'], true)) {
            throw new RuntimeException('An explicit audit.retention_days tariff is required.');
        }
        $count = $archive->handle($context->resolve(), (int) $days);
        $this->info("Archived {$count} audit partitions.");

        return self::SUCCESS;
    }
}
