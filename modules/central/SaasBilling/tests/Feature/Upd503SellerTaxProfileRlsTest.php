<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Feature;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/BilliumSchemaAndPrivilegeAuditTest.php';

#[Group('postgres')]
final class Upd503SellerTaxProfileRlsTest extends BilliumDatabaseTestCase
{
    public function test_seller_tax_profiles_have_nonoverlapping_periods_and_group_b_isolation(): void
    {
        $owner = $this->owner()->getPdo();
        $seller = 'p83-'.bin2hex(random_bytes(8));
        $period = '["2026-01-01T00:00:00+03:00","2027-01-01T00:00:00+03:00")';
        $insert = $owner->prepare(<<<'SQL'
            INSERT INTO billing.cp_tax_seller_profiles (seller_ref, environment, inn, tax_system, vat_regime, valid_period)
            VALUES (?, ?, '1234567890', 'osno', 'standard_22', CAST(? AS tstzrange))
            SQL);
        try {
            $insert->execute([$seller, 'test', $period]);
            $insert->execute([$seller, 'live', $period]);
            $insert->execute([$seller.'-other', 'test', $period]);
            try {
                $insert->execute([$seller, 'test', '["2026-09-01T00:00:00+03:00","2027-01-01T00:00:00+03:00")']);
                self::fail('Overlapping period was accepted for the same seller and environment.');
            } catch (PDOException $failure) {
                self::assertSame('23P01', $failure->getCode());
            }
            $insert->execute([$seller, 'test', '["2027-01-01T00:00:00+03:00","2028-01-01T00:00:00+03:00")']);
            $catalog = $owner->query(<<<'SQL'
                SELECT relrowsecurity, relforcerowsecurity FROM pg_catalog.pg_class
                WHERE oid = 'billing.cp_tax_seller_profiles'::regclass
                SQL)->fetch(PDO::FETCH_ASSOC);
            self::assertSame(['relrowsecurity' => true, 'relforcerowsecurity' => false], $catalog);

            foreach (['cp_runtime', 'cp_worker'] as $role) {
                $runtime = $this->connect($role);
                $runtime->beginTransaction();
                try {
                    $scope = $runtime->prepare(<<<'SQL'
                        SELECT pg_catalog.set_config('billium.seller_ref', ?, true),
                            pg_catalog.set_config('billium.environment', ?, true),
                            pg_catalog.set_config('billium.installation_ref', 'unrelated', true)
                        SQL);
                    $query = $runtime->prepare('SELECT count(*) FROM billing.cp_tax_seller_profiles WHERE seller_ref IN (?, ?)');
                    $query->execute([$seller, $seller.'-other']);
                    self::assertSame(0, (int) $query->fetchColumn());
                    foreach ([[$seller, 'test', 2], [$seller, 'live', 1], [$seller.'-other', 'test', 1], [$seller, '', 0]] as [$ref, $env, $count]) {
                        $scope->execute([$ref, $env]);
                        $query->execute([$seller, $seller.'-other']);
                        self::assertSame($count, (int) $query->fetchColumn());
                    }
                } finally {
                    $runtime->rollBack();
                }
            }
        } finally {
            $cleanup = $owner->prepare('DELETE FROM billing.cp_tax_seller_profiles WHERE seller_ref IN (?, ?)');
            $cleanup->execute([$seller, $seller.'-other']);
        }
    }
}
