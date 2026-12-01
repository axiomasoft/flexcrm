<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Application;

use DateTimeImmutable;
use DomainException;
use FlexCrm\Modules\SaasBilling\Contracts\Account62ReconciliationPort;
use FlexCrm\Modules\SaasBilling\Domain\Accounting\Account62ReconciliationPolicy;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

final readonly class RunAccount62ReconciliationHandler
{
    public const DAILY_AT_UTC = '03:00';

    public function __construct(
        private Account62ReconciliationPort $runs,
        private Account62ReconciliationPolicy $policy,
        private LoggerInterface $financeAlerts,
    ) {}

    /** Supply a complete, trusted RUB snapshot for both ledgers at the given watermark. */
    public function execute(BillingScope $scope, string $start, string $end, int $watermark, array $positions): array
    {
        self::assertPeriod($start, $end);
        if ($watermark < 0) {
            throw new InvalidArgumentException('Invalid reconciliation watermark.');
        }
        $result = $this->policy->evaluate($positions);
        $id = $this->runs->record($scope, $start, $end, $watermark, $result);
        if ($result['status'] === 'mismatch') {
            $this->financeAlerts->critical('Account 62 reconciliation failed.', [
                'severity' => 'P1',
                'run_id' => $id,
                'installation_ref' => $scope->installationRef,
                'seller_ref' => $scope->sellerRef,
                'environment' => $scope->environment,
                'period_start' => $start,
                'period_end' => $end,
                'watermark_seq' => $watermark,
            ]);
        }

        return ['id' => $id] + $result;
    }

    public function assertCanClose(BillingScope $scope, string $start, string $end, int $requiredWatermark): void
    {
        self::assertPeriod($start, $end);
        $run = $this->runs->latest($scope, $start, $end);
        if ($requiredWatermark < 0 || $run === null || $run['status'] !== 'matched'
            || (int) $run['watermark_seq'] !== $requiredWatermark
            || $run['break_diagnostics'] !== [] || (int) $run['delta_62_01_minor'] !== 0 || (int) $run['delta_62_02_minor'] !== 0) {
            throw new DomainException('Automated period close requires a matched Account 62 run at the closing watermark.');
        }
    }

    public static function assertPeriod(string $start, string $end): void
    {
        foreach ([$start, $end] as $date) {
            if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date)
                || (DateTimeImmutable::createFromFormat('!Y-m-d', $date) ?: null)?->format('Y-m-d') !== $date
                || str_starts_with($date, '0000-')) {
                throw new InvalidArgumentException('Invalid reconciliation date.');
            }
        }
        if ($end < $start) {
            throw new InvalidArgumentException('Invalid reconciliation period.');
        }
    }
}
