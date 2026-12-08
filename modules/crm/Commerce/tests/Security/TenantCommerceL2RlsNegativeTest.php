<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Tests\Security;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Sales\Tests\Integration\CrmPostgresTestCase;
use FlexCrm\Modules\Commerce\Contracts\CommerceGateway;
use FlexCrm\Modules\Commerce\Domain\StoreScopeGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use PDO;

require_once dirname(__DIR__, 3).'/Crm/tests/Integration/CrmPostgresTestCase.php';

final class TenantCommerceL2RlsNegativeTest extends CrmPostgresTestCase
{
    public function test_runtime_reads_no_foreign_rows_and_cannot_insert_for_another_company(): void
    {
        $store = UuidV7::generate();
        $channel = UuidV7::generate();
        $deal = UuidV7::generate();
        $quote = UuidV7::generate();
        $order = UuidV7::generate();
        $admin = self::admin();
        $admin->beginTransaction();
        try {
            self::sql($admin, 'INSERT INTO commerce.tcom_company_stores (company_id, store_id, channel_id, org_path) VALUES (?, ?, ?, ?)',
                [$this->companyA, $store, $channel, 'company_a']);
            $admin->commit();
        } finally {
            if ($admin->inTransaction()) {
                $admin->rollBack();
            }
        }
        try {
            $this->assertRuntimeIsolation(self::runtime(), $store, $channel, $deal, $quote, $order);
        } finally {
            self::sql($admin, 'DELETE FROM commerce.tcom_company_stores WHERE company_id = ? AND store_id = ?', [$this->companyA, $store]);
        }
    }

    private function assertRuntimeIsolation(PDO $pdo, string $store, string $channel, string $deal, string $quote, string $order): void
    {
        $pdo->beginTransaction();
        try {
            $this->scope($pdo, $this->companyA);
            $link = 'INSERT INTO commerce.tcom_deal_quote_links (company_id, deal_id, quote_kind, commerz_quote_id) VALUES (?, ?, ?, ?)';
            $snapshot = <<<'SQL'
                INSERT INTO commerce.tcom_order_fx_snapshots
                    (company_id, order_id, quote_id, org_path, quote_currency, fx_rate, fx_source,
                     fx_rate_date, quote_total_minor, base_total_minor, snapshot_sha256, finalized_at)
                VALUES (?, ?, ?, 'company_a', 'RUB', 1, 'identity', current_date, 1, 1, repeat('a',64), clock_timestamp())
                SQL;
            self::sql($pdo, $link, [$this->companyA, $deal, 'negotiated_quote', $quote]);
            self::sql($pdo, $snapshot, [$this->companyA, $order, $quote]);
            $tables = [
                'tcom_company_stores' => ['store_id', $store],
                'tcom_deal_quote_links' => ['commerz_quote_id', $quote],
                'tcom_order_fx_snapshots' => ['order_id', $order],
            ];
            $assertRows = static function (int $expected) use ($pdo, $tables): void {
                foreach ($tables as $table => [$column, $id]) {
                    self::assertSame($expected, (int) self::sql($pdo, "SELECT count(*) FROM commerce.{$table} WHERE {$column} = ?", [$id])->fetchColumn());
                }
            };
            $assertRows(1);
            $this->scope($pdo, $this->companyB);
            $assertRows(0);
            $this->expectSqlState($pdo, '42501', fn () => self::sql($pdo, $link,
                [$this->companyA, $deal, 'quote_request', UuidV7::generate()]));
            $this->expectSqlState($pdo, '42501', fn () => self::sql($pdo, $snapshot,
                [$this->companyA, UuidV7::generate(), $quote]));
            $this->expectSqlState($pdo, '42501', fn () => self::sql($pdo,
                'INSERT INTO commerce.tcom_company_stores (company_id, store_id, channel_id, org_path) VALUES (?, ?, ?, ?)',
                [$this->companyA, UuidV7::generate(), UuidV7::generate(), 'wrong_company']));
        } finally {
            $pdo->rollBack();
        }
    }

    public function test_guard_denies_a_store_or_quote_the_active_company_cannot_see(): void
    {
        $port = $this->createMock(CommerceGateway::class);
        $store = ['company_id' => $this->companyB, 'store_id' => UuidV7::generate(), 'channel_id' => UuidV7::generate()];
        $foreign = UuidV7::generate();
        $port->expects(self::once())->method('findStore')->with($this->companyB, $foreign, $store['channel_id'])->willReturn(null);
        $port->expects(self::once())->method('findRecord')->with($store, 'negotiated_quote', $foreign, false)->willReturn(null);
        $guard = new StoreScopeGuard($port);

        foreach ([
            fn () => $guard->requireStore($this->companyB, $foreign, $store['channel_id']),
            fn () => $guard->requireRecord($store, 'negotiated_quote', $foreign),
        ] as $read) {
            try {
                $read();
                self::fail('A record outside active store scope was admitted.');
            } catch (DomainProblem $error) {
                self::assertSame(404, $error->httpStatus());
            }
        }
    }
}
