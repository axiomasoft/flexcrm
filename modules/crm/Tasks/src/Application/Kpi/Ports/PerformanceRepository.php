<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Kpi\Ports;

use FlexCrm\Modules\Tasks\Domain\Kpi\PerformanceMetric;

interface PerformanceRepository
{
    public function increment(object $db, string $company, string $user, string $day, PerformanceMetric $metric, int $amount): void;

    public function reconcile(object $db, string $company, string $day): void;

    /** @return list<array<string, int|string>> */
    public function performance(string $company, string $user, string $from, string $through): array;
}
