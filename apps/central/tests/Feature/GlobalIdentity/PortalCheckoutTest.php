<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\GlobalIdentity;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Billing\Application\Contracts\CheckoutPaymentProvider;
use FlexCrm\Modules\Billing\Domain\ValueObjects\CheckoutPaymentIntent;
use FlexCrm\Modules\Entitlements\Domain\Contracts\CatalogRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgCatalogRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/IdentityInvariantsH1H4Test.php';

#[Group('identity-integration')]
final class PortalCheckoutTest extends TestCase
{
    private const string ORDERS = '/api/v1/storefront/orders';

    public function test_buyer_with_no_membership_can_reserve_multiple_crms_without_starting_a_payment(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $app = $fixture->app;
            $manifest = PgCatalogRepository::loadCatalogManifestFile($app->basePath('../../architecture/catalogs/tariff-catalog.v2.json'));
            $catalog = $this->createMock(CatalogRepository::class);
            $catalog->expects(self::once())->method('findPublishedVersion')->willReturn($manifest['version']);
            $catalog->expects(self::once())->method('findComponentBySlot')
                ->with($manifest['version']['id'], 'plan:base')
                ->willReturn(array_column($manifest['components'], null, 'slot_key')['plan:base']);
            $app->instance(CatalogRepository::class, $catalog);
            $cart = ['lines' => [['seats' => 10], ['seats' => 3]]];
            $preview = $fixture->call('POST', '/api/v1/storefront/preview', $cart, spa: false);
            self::assertSame(200, $preview->getStatusCode(), $preview->getContent());
            self::assertSame(1937000, $fixture->body($preview)['net_minor']);

            $owner = $fixture->identity();
            $fixture->db->table('identity.cp_identities')->where('id', $owner)->update(['email_verified_at' => now()]);
            self::assertSame([], $fixture->login()['accounts']);
            $headers = ['Idempotency-Key' => UuidV7::generate()];
            $first = $fixture->call('POST', self::ORDERS, $cart, $headers);
            self::assertSame(200, $first->getStatusCode(), $first->getContent());
            $order = $fixture->body($first);
            $path = self::ORDERS.'/'.$order['order_id'];
            self::assertSame('quoted', $order['status']);
            self::assertSame(2363140, $order['quote']['gross_minor']);
            self::assertCount(2, array_unique(array_column($order['quote']['lines'], 'account_id')));
            self::assertSame($order['order_id'], $fixture->body($fixture->call('POST', self::ORDERS, $cart, $headers))['order_id']);
            self::assertSame(2, $fixture->db->table('provisioning.cp_account_reservations')->count());
            self::assertSame(409, $fixture->call('POST', self::ORDERS, ['lines' => [['seats' => 1]]], $headers)->getStatusCode());
            self::assertSame(0, $fixture->db->table('billing.cp_checkout_orders')->count());
            self::assertCount(1, $fixture->body($fixture->call('GET', self::ORDERS))['orders']);

            $body = ['quote_hash' => $order['quote_hash']];
            $disabled = $fixture->call('POST', $path.'/payment', $body);
            self::assertSame(501, $disabled->getStatusCode(), $disabled->getContent());
            self::assertSame('billing.payment_provider_unconfigured', $fixture->body($disabled)['error_code']);
            self::assertNull($fixture->body($fixture->call('GET', $path))['operation_id']);
            self::assertSame(409, $fixture->call('POST', $path.'/payment', ['quote_hash' => str_repeat('0', 64)])->getStatusCode());

            $provider = $this->createMock(CheckoutPaymentProvider::class);
            $provider->method('isConfigured')->willReturn(true);
            $provider->expects(self::once())->method('start')->willReturnCallback(
                static function (CheckoutPaymentIntent $intent) use ($fixture, $owner): string {
                    self::assertSame(0, $fixture->db->transactionLevel());
                    self::assertSame($owner, $intent->payerId);
                    self::assertSame(2363140, $intent->total->toInt());

                    return 'https://payments.example.test/'.$intent->operationId;
                },
            );
            $provider->expects(self::once())->method('lookup')->willReturnCallback(
                static fn (string $operationId): string => 'https://payments.example.test/'.$operationId,
            );
            $app->instance(CheckoutPaymentProvider::class, $provider);
            $accepted = $fixture->call('POST', $path.'/payment', $body);
            self::assertSame(200, $accepted->getStatusCode(), $accepted->getContent());
            self::assertSame($fixture->body($accepted), $fixture->body($fixture->call('POST', $path.'/payment', $body)));
            self::assertSame('payment_pending', $fixture->body($fixture->call('GET', $path))['status']);
            self::assertSame(0, $fixture->db->table('provisioning.cp_accounts')->count());
        }, additionalMigrations: [
            '2026_12_16_000001_create_account_reservations.php',
            '2026_12_16_000002_create_checkout_orders.php',
        ]);
    }
}
