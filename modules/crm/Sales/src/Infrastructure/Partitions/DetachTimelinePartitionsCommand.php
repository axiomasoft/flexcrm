<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Partitions;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

final class DetachTimelinePartitionsCommand extends Command
{
    protected $signature = 'crm:detach-timeline-partitions
        {month : Retired UTC month in YYYY-MM format}
        {resource : Expected tenant binding resource_ref}
        {incarnation : Expected tenant database incarnation}
        {generation : Expected recovery generation}';

    protected $description = 'Detach the retired CRM timeline target and entry partitions, preserving both for archival';

    public function handle(DatabaseManager $database, TimelinePartitionManager $partitions): int
    {
        $month = (string) $this->argument('month');
        if (preg_match('/\A[0-9]{4}-(0[1-9]|1[0-2])\z/', $month) !== 1) {
            $this->error('Enter a UTC month in YYYY-MM format.');
            return self::INVALID;
        }

        $partitions->detach(
            $database->connection('pgsql'),
            $database->connection('tenant_direct'),
            new DateTimeImmutable($month.'-01', new DateTimeZone('UTC')),
            (string) $this->argument('resource'),
            (string) $this->argument('incarnation'),
            (string) $this->argument('generation'),
        );

        return self::SUCCESS;
    }
}
