<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Analytics\Ports;

use DateTimeImmutable;
use FlexCrm\Modules\Crm\Domain\Analytics\AnalyticsReport;
use Illuminate\Database\ConnectionInterface;

interface AnalyticsRepository
{
    /** @return list<array<string, mixed>> */
    public function read(ConnectionInterface $db, string $company, AnalyticsReport $report, ?string $date): array;

    public function refreshDaily(ConnectionInterface $db, string $company, DateTimeImmutable $day): void;

    public function closeForecast(ConnectionInterface $db, string $company, DateTimeImmutable $day): void;
}
