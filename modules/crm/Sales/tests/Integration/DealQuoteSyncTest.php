<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Sales\Application\Deal\Services\SyncDealQuoteService;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesEventPublisher;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Deal\SyncedQuote;
use FlexCrm\Modules\Sales\Domain\Money\DealTotalsCalculator;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgDealItemsRepository;

require_once __DIR__.'/CrmSalesPostgresTestCase.php';

final class DealQuoteSyncTest extends CrmSalesPostgresTestCase
{
    public function testQuoteReplayDoesNotReplaceItemsOrAdvanceTheDealVersion(): void
    {
        $pdo = self::runtime();
        [$db, $database, $records, $stages] = $this->sales($pdo);
        $db->beginTransaction();
        try {
            $this->scope($pdo, $this->companyA);
            [$pipeline] = $this->pipeline($pdo, SalesEntity::Deal);
            $deal = $stages->initialize(SalesEntity::Deal, $pipeline, ['title' => 'Deal', 'owner_id' => $this->actor]);
            $sync = new SyncDealQuoteService($records, new PgDealItemsRepository($database), new DealTotalsCalculator(),
                $this->createStub(SalesEventPublisher::class));
            $quote = new SyncedQuote(UuidV7::generate(), 'negotiated_quote', 'sent', 1, 'RUB', 122, [[
                'name' => 'Item', 'quantity' => '1', 'unit_price_minor' => '122', 'quote_line_key' => 'line-1',
                'tax_mode' => 'included', 'tax_rate_code' => 'vat_22',
            ]]);
            self::assertSame(22, $sync->attachSyncedQuoteItems($deal['id'], $quote)->taxTotalMinor);
            $updated = $records->find(SalesEntity::Deal, $deal['id']);
            self::assertSame('synced_quote', $updated['amount_mode']);
            self::assertTrue($updated['fx_snapshot_locked']);
            $sync->attachSyncedQuoteItems($deal['id'], $quote);
            self::assertSame($updated['version'], $records->find(SalesEntity::Deal, $deal['id'])['version']);

            $orderId = UuidV7::generate();
            $sync->linkOrder($deal['id'], $quote->id, $orderId);
            self::assertSame($orderId, $records->find(SalesEntity::Deal, $deal['id'])['commerz_order_id']);
            $this->expectSqlState($pdo, '23514', fn () =>
                self::sql($pdo, 'UPDATE crm.crm_deals SET fx_rate = 2 WHERE id = ?', [$deal['id']]));
            try {
                $sync->linkOrder($deal['id'], $quote->id, UuidV7::generate());
                self::fail('A linked order is immutable.');
            } catch (DomainProblem $error) {
                self::assertSame('sales.deal_order_conflict', $error->errorCode);
            }
        } finally {
            $db->rollBack();
        }
    }
}
