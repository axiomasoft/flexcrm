<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Domain\Accounting;

use InvalidArgumentException;

final class Account62ReconciliationPolicy
{
    /**
     * One end-of-period snapshot at a common watermark, with missing side balances explicitly zero-filled.
     *
     * @param list<array{customer_account_id: string, contract_id: string, ar_open_62_01_minor: int,
     *   gl_open_62_01_minor: int, ar_advances_62_02_minor: int, gl_advances_62_02_minor: int}> $positions
     */
    public function evaluate(array $positions): array
    {
        $totals = [
            'ar_open_62_01_minor' => 0,
            'gl_open_62_01_minor' => 0,
            'ar_advances_62_02_minor' => 0,
            'gl_advances_62_02_minor' => 0,
        ];
        $seen = $diagnostics = [];
        foreach ($positions as $position) {
            $account = $position['customer_account_id'] ?? null;
            $contract = $position['contract_id'] ?? null;
            if (!is_string($account) || $account === '' || !is_string($contract) || $contract === '') {
                throw new InvalidArgumentException('Reconciliation requires customer and contract identities.');
            }
            $key = json_encode([$account, $contract], JSON_THROW_ON_ERROR);
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Duplicate Account 62 position.');
            }
            $seen[$key] = true;
            foreach ($totals as $column => $total) {
                $balance = $position[$column] ?? null;
                if (!is_int($balance) || $balance < 0 || $balance > PHP_INT_MAX - $total) {
                    throw new InvalidArgumentException('Invalid Account 62 minor-unit balance.');
                }
                $totals[$column] += $balance;
            }

            if ($position['gl_open_62_01_minor'] > 0 && $position['gl_advances_62_02_minor'] > 0) {
                $diagnostics[] = ['reason' => 'unfolded_position', 'customer_account_id' => $account, 'contract_id' => $contract];
            }
        }
        $openDelta = $totals['ar_open_62_01_minor'] - $totals['gl_open_62_01_minor'];
        $advanceDelta = $totals['ar_advances_62_02_minor'] - $totals['gl_advances_62_02_minor'];
        if ($openDelta !== 0 || $advanceDelta !== 0) {
            $diagnostics[] = [
                'reason' => 'balance_drift',
                'delta_62_01_minor' => (string) $openDelta,
                'delta_62_02_minor' => (string) $advanceDelta,
            ];
        }

        return $totals + [
            'status' => $diagnostics === [] ? 'matched' : 'mismatch',
            'break_diagnostics' => $diagnostics,
        ];
    }
}
