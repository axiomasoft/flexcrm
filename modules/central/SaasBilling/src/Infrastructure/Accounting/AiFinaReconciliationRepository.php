<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Accounting;

use FlexCrm\Modules\SaasBilling\Contracts\Account62ReconciliationPort;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

final readonly class AiFinaReconciliationRepository implements Account62ReconciliationPort
{
    private const TABLE = 'billing.cp_aifina_reconciliation_runs';

    public function __construct(private DatabaseManager $databases) {}

    public function record(BillingScope $scope, string $start, string $end, int $watermark, array $result): string
    {
        $result['break_diagnostics'] = json_encode($result['break_diagnostics'], JSON_THROW_ON_ERROR);

        return AiFinaExportCursorRepository::inScope($this->databases, $scope,
            static fn (Connection $db, array $key): string => $db->table(self::TABLE)->insertGetId($key + [
                'period_start' => $start,
                'period_end' => $end,
                'watermark_seq' => $watermark,
            ] + $result));
    }

    public function latest(BillingScope $scope, string $start, string $end): ?array
    {
        return AiFinaExportCursorRepository::inScope($this->databases, $scope, static function (
            Connection $db, array $key,
        ) use ($start, $end): ?array {
            $row = $db->table(self::TABLE)->where($key + ['period_start' => $start, 'period_end' => $end])
                ->orderByDesc('watermark_seq')->orderByDesc('created_at')->orderByDesc('id')->first();
            if ($row === null) {
                return null;
            }

            $row = (array) $row;
            foreach ($row as $column => $value) {
                if ($column === 'watermark_seq' || str_ends_with($column, '_minor')) {
                    $row[$column] = (string) $value;
                }
            }
            $row['break_diagnostics'] = json_decode($row['break_diagnostics'], true, flags: JSON_THROW_ON_ERROR);

            return $row;
        });
    }
}
