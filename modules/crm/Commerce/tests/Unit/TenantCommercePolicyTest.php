<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Tests\Unit;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use FlexCrm\Modules\Commerce\Domain\FxSnapshotPolicy;
use FlexCrm\Modules\Commerce\Domain\StockModePolicy;
use FlexChassis\Kernel\Problem\DomainProblem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TenantCommercePolicyTest extends TestCase
{
    public function test_foreign_currency_snapshot_uses_exact_minor_units_and_rounds_once(): void
    {
        $snapshot = (new FxSnapshotPolicy())->capture([
            'base_currency' => 'RUB', 'currency' => 'JPY', 'fx_rate' => '0.60707071',
            'fx_source' => 'cbr_rf', 'fx_rate_date' => '2026-12-01',
        ], 'JPY', 5);

        self::assertSame('0.60707071', $snapshot['fx_rate']);
        self::assertSame(304, $snapshot['base_total_minor']);
        self::assertSame(5, $snapshot['quote_total_minor']);
    }

    public function test_identity_snapshot_preserves_the_full_bigint_range(): void
    {
        $snapshot = (new FxSnapshotPolicy())->capture($this->identity(), 'RUB', PHP_INT_MAX);
        self::assertSame(PHP_INT_MAX, $snapshot['base_total_minor']);
        self::assertSame('1.00000000', $snapshot['fx_rate']);
    }

    #[DataProvider('invalidTerms')]
    public function test_rejects_imprecise_or_invalid_fx(array $overrides): void
    {
        $this->expectException(DomainProblem::class);
        (new FxSnapshotPolicy())->capture($overrides + $this->identity(), 'RUB', 100);
    }

    public static function invalidTerms(): iterable
    {
        yield 'noninteger JSON number' => [['fx_rate' => json_decode('1.0', true, flags: JSON_THROW_ON_ERROR)]];
        yield 'identity must use unity' => [['fx_rate' => '1.00000001']];
        yield 'invalid date' => [['fx_rate_date' => '2026-02-29']];
        yield 'invalid source' => [['fx_source' => 'operator']];
        yield 'strict scale' => [['fx_rate' => '1.000000001']];
    }

    public function test_only_inventory_and_unlimited_are_stock_modes(): void
    {
        self::assertSame(StockModePolicy::Inventory, StockModePolicy::validate('inventory'));
        self::assertSame(StockModePolicy::Unlimited, StockModePolicy::validate('unlimited'));
        $this->expectException(DomainProblem::class);
        StockModePolicy::validate('Inventory');
    }

    private function identity(): array
    {
        return [
            'base_currency' => 'RUB', 'currency' => 'RUB', 'fx_rate' => '1', 'fx_source' => 'identity', 'fx_rate_date' => '2026-12-01',
        ];
    }
}
