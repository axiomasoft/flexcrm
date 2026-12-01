<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Unit;

use DomainException;
use FlexCrm\Modules\SaasBilling\Application\RunAccount62ReconciliationHandler;
use FlexCrm\Modules\SaasBilling\Contracts\Account62ReconciliationPort;
use FlexCrm\Modules\SaasBilling\Domain\Accounting\Account62ReconciliationPolicy;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class Account62ReconciliationGateTest extends TestCase
{
    #[TestWith([100, 0, null])]
    #[TestWith([99, 0, 'balance_drift'])]
    #[TestWith([100, 1, 'unfolded_position'])]
    public function test_close_uses_persisted_reconciliation_gate(int $glOpen, int $advances, ?string $break): void
    {
        $scope = new BillingScope('installation', 'seller', 'test');
        $start = '2026-01-01';
        $end = '2026-03-31';
        $result = null;
        $runs = $this->createMock(Account62ReconciliationPort::class);
        $runs->expects($this->once())->method('record')->willReturnCallback(
            static function (BillingScope $scope, string $start, string $end, int $watermark, array $data) use (&$result): string {
                $result = $data + [
                    'watermark_seq' => (string) $watermark,
                    'delta_62_01_minor' => (string) ($data['ar_open_62_01_minor'] - $data['gl_open_62_01_minor']),
                    'delta_62_02_minor' => (string) ($data['ar_advances_62_02_minor'] - $data['gl_advances_62_02_minor']),
                ];

                return 'run-1';
            },
        );
        $runs->expects($this->once())->method('latest')->with($scope, $start, $end)->willReturnCallback(static function () use (&$result): ?array {
            return $result;
        });
        $alerts = $this->createMock(LoggerInterface::class);
        $alerts->expects($break === null ? $this->never() : $this->once())->method('critical');
        $handler = new RunAccount62ReconciliationHandler($runs, new Account62ReconciliationPolicy(), $alerts);
        $run = $handler->execute($scope, $start, $end, 23, [[
            'customer_account_id' => 'customer',
            'contract_id' => 'contract',
            'ar_open_62_01_minor' => 100,
            'gl_open_62_01_minor' => $glOpen,
            'ar_advances_62_02_minor' => $advances,
            'gl_advances_62_02_minor' => $advances,
        ]]);
        self::assertSame($break === null ? 'matched' : 'mismatch', $run['status']);
        self::assertSame($break, $run['break_diagnostics'][0]['reason'] ?? null);
        if ($break !== null) {
            $this->expectException(DomainException::class);
        }
        $handler->assertCanClose($scope, $start, $end, 23);
    }
}
