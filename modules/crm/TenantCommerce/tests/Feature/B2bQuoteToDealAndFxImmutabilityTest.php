<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Tests\Feature;

use Commerz\B2b\BusinessUnits\Contracts\BusinessUnits;
use Commerz\B2b\BusinessUnits\Data\AssignAssociate;
use Commerz\B2b\BusinessUnits\Data\CreateBusinessUnit;
use Commerz\B2b\BusinessUnits\Enums\AssociateRole;
use Commerz\Identity\CustomerRef;
use Commerz\Money\Currency;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\Crm\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Crm\Tests\Integration\CrmSalesPostgresTestCase;
use FlexCrm\Modules\TenantCommerce\Application\Actions\ConvertQuoteToOrderHandler;
use FlexCrm\Modules\TenantCommerce\Application\Actions\ManageCatalogHandler;
use FlexCrm\Modules\TenantCommerce\Application\Services\B2bQuoteWorkflowHandler;
use FlexCrm\Modules\TenantCommerce\Domain\StoreScopeGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;

require_once dirname(__DIR__, 3).'/Crm/tests/Integration/CrmSalesPostgresTestCase.php';

final class B2bQuoteToDealAndFxImmutabilityTest extends CrmSalesPostgresTestCase
{
    public function test_b2b_conversion_is_replayable_and_freezes_the_deal_and_order_fx(): void
    {
        $pdo = self::runtime();
        [$db, $database, $records, $stages] = $this->sales($pdo);
        $store = UuidV7::generate();
        $channel = UuidV7::generate();
        $admin = self::admin();
        self::sql($admin, 'INSERT INTO commerce.tcom_company_stores (company_id, store_id, channel_id, org_path) VALUES (?, ?, ?, ?)',
            [$this->companyA, $store, $channel, 'company_a']);
        try {
            $app = $this->application($db, $database);
            $db->beginTransaction();
            $this->scope($pdo, $this->companyA);
            $scope = $this->seedCatalog($app, $db, $store, $channel);

            [$pipeline] = $this->pipeline($pdo, SalesEntity::Deal);
            $deal = $stages->initialize(SalesEntity::Deal, $pipeline, ['title' => 'Quote conversion', 'owner_id' => $this->actor]);
            $quote = $this->approveQuote($app, $db, $scope, $deal['id']);
            $convert = $app->make(ConvertQuoteToOrderHandler::class);
            $order = $convert->execute($scope, $quote);
            self::assertSame($order['id'], $convert->execute($scope, $quote)['id']);
            self::assertSame(250, (int) $order['total_minor']);

            $deal = $records->find(SalesEntity::Deal, $deal['id']);
            self::assertSame($order['id'], $deal['commerz_order_id']);
            self::assertSame(250, (int) $deal['amount_minor']);
            self::assertTrue($deal['fx_snapshot_locked']);
            $snapshot = $db->table('commerce.tcom_order_fx_snapshots')->where('order_id', $order['id'])->first();
            self::assertSame($quote, $snapshot->quote_id);
            self::assertSame(250, (int) $snapshot->base_total_minor);
            self::assertSame('identity', $snapshot->fx_source);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $snapshot->snapshot_sha256);
            $this->expectSqlState($pdo, '55000', fn () =>
                self::sql($pdo, 'UPDATE commerce.tcom_order_fx_snapshots SET fx_rate = 2 WHERE order_id = ?', [$order['id']]));
            $this->expectSqlState($pdo, '55000', fn () =>
                self::sql($pdo, 'DELETE FROM commerce.tcom_order_fx_snapshots WHERE order_id = ?', [$order['id']]));
        } finally {
            if ($db->transactionLevel() > 0) {
                $db->rollBack();
            }
            self::sql($admin, 'DELETE FROM commerce.tcom_company_stores WHERE company_id = ? AND store_id = ?', [$this->companyA, $store]);
        }
    }

    private function application(PostgresConnection $db, ScopedDatabasePort $database): Application
    {
        $root = dirname(__DIR__, 5);
        $app = require $root.'/apps/crm/bootstrap/app.php';
        try {
            $app->make(Kernel::class)->bootstrap();
        } finally {
            restore_error_handler();
            restore_exception_handler();
        }
        $app->instance(ScopedDatabasePort::class, $database);
        $app->make('config')->set('database.connections.tenant', ['driver' => 'pgsql', 'database' => getenv('DB_DATABASE')]);
        $app->make('db')->extend('tenant', static fn (): PostgresConnection => $db);

        return $app;
    }

    private function seedCatalog(Application $app, PostgresConnection $db, string $store, string $channel): array
    {
        $time = $db->raw('pg_catalog.statement_timestamp()');
        $ts = ['created_at' => $time, 'updated_at' => $time];
        $db->table('commerce.cmz_stores')->insert([
            'id' => $store, 'code' => $store, 'name' => 'Commerce test', 'default_currency' => 'RUB',
        ] + $ts);
        $db->table('commerce.cmz_channels')->insert([
            'id' => $channel, 'store_id' => $store, 'code' => $channel, 'name' => 'Test channel',
            'default_currency' => 'RUB', 'currencies' => '["RUB"]', 'default_locale' => 'en', 'locales' => '["en"]',
        ] + $ts);
        $scope = $app->make(StoreScopeGuard::class)->requireStore($this->companyA, $store, $channel);
        $catalog = $app->make(ManageCatalogHandler::class);
        $product = $catalog->execute($scope, 'products', 'create', null, ['name' => 'Test service', 'handle' => 'service']);
        $variant = $product['variants'][0]['id'];
        $catalog->execute($scope, 'price-lists', 'create', null, [
            'name' => 'Test prices', 'code' => 'test-prices', 'prices' => [['variant_id' => $variant, 'amount_minor' => '150']],
        ]);

        return $scope + ['variant_id' => $variant];
    }

    private function approveQuote(Application $app, PostgresConnection $db, array $store, string $deal): string
    {
        $contact = UuidV7::generate();
        $db->table('crm.crm_contacts')->insert([
            'id' => $contact, 'full_name' => 'Buyer', 'normalized_full_name' => 'buyer', 'company_id' => $this->companyA,
        ]);
        $units = $app->make(BusinessUnits::class);
        $unit = $units->create(new CreateBusinessUnit(UuidV7::generate(), 'Test buyer company', Currency::of('RUB')));
        $units->assignAssociate(new AssignAssociate($unit->id, CustomerRef::of('crm_contact', $contact), AssociateRole::Buyer));
        $time = $db->raw('pg_catalog.statement_timestamp()');
        $db->table('commerce.cmz_entity_links')->insert([
            'id' => UuidV7::generate(), 'link_code' => 'flexcrm.channel_business_unit', 'left_type' => 'channel',
            'left_id' => $store['channel_id'], 'right_type' => 'business_unit', 'right_id' => $unit->id->value,
            'created_at' => $time, 'updated_at' => $time,
        ]);
        $quotes = $app->make(B2bQuoteWorkflowHandler::class);
        $request = $quotes->execute($store, 'request', null, [
            'deal_id' => $deal, 'buyer_id' => $contact, 'business_unit_id' => $unit->id->value,
            'lines' => [['line_id' => 'line-1', 'variant_id' => $store['variant_id'], 'quantity' => 2]],
        ]);
        $staged = $quotes->execute($store, 'stage', $request['id'], []);
        $offer = $quotes->execute($store, 'approve', $staged['id'], []);
        $renegotiated = $quotes->execute($store, 'renegotiate', $offer['id'], ['comment' => 'Please lower the price.']);
        $revised = $quotes->execute($store, 'update', $renegotiated['id'], [
            'lines' => [['line_id' => 'line-1', 'unit_price_minor' => 125]],
        ]);

        return $quotes->execute($store, 'approve', $revised['id'], [])['id'];
    }
}
