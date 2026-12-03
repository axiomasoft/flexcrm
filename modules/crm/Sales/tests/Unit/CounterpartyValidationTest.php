<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use FlexCrm\Modules\Sales\Domain\Contact\ChannelNormalizer;
use FlexCrm\Modules\Sales\Domain\Contact\CompanyLinkRule;
use FlexCrm\Modules\Sales\Domain\Counterparty\FiasAddress;
use FlexCrm\Modules\Sales\Domain\Counterparty\Inn;
use FlexCrm\Modules\Sales\Domain\Counterparty\Kpp;
use FlexCrm\Modules\Sales\Domain\Counterparty\Ogrn;
use FlexCrm\Modules\Sales\Domain\Pipeline\StageRule;
use FlexCrm\Modules\Sales\Domain\Share\EntityShareRule;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

final class CounterpartyValidationTest extends TestCase
{
    /** @param class-string<Inn|Ogrn|Kpp> $type */
    #[DataProvider('validIdentifiers')]
    public function testAcceptsValidIdentifiers(string $type, string $value): void
    {
        self::assertSame($value, (new $type($value))->value);
    }

    /** @param class-string<Inn|Ogrn|Kpp> $type */
    #[DataProvider('invalidIdentifiers')]
    public function testRejectsInvalidIdentifiers(string $type, string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        new $type($value);
    }

    public static function validIdentifiers(): iterable
    {
        yield 'company INN' => [Inn::class, '7707083893'];
        yield 'person INN' => [Inn::class, '500100732259'];
        yield 'OGRN' => [Ogrn::class, '1027700132195'];
        yield 'OGRNIP' => [Ogrn::class, '304500116000157'];
        yield 'Latin KPP' => [Kpp::class, '7707AZ001'];
    }

    public static function invalidIdentifiers(): iterable
    {
        yield 'company INN checksum' => [Inn::class, '7707083894'];
        yield 'person INN first checksum' => [Inn::class, '500100732249'];
        yield 'person INN second checksum' => [Inn::class, '500100732258'];
        yield 'OGRN checksum' => [Ogrn::class, '1027700132196'];
        yield 'OGRNIP checksum' => [Ogrn::class, '304500116000158'];
        yield 'KPP Cyrillic' => [Kpp::class, '7707АZ001'];
        yield 'KPP lowercase' => [Kpp::class, '7707aZ001'];
    }

    public function testNormalizesSharedChannels(): void
    {
        self::assertSame('+74951234567', ChannelNormalizer::phone('+7 (495) 123-45-67'));
        self::assertSame('ops@example.org', ChannelNormalizer::email(' OPS@Example.ORG '));
    }

    public function testRequiresInternationalPhone(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ChannelNormalizer::phone('8 495 1234567');
    }

    public function testAcceptsGarAddress(): void
    {
        $address = ['source' => 'gar', 'gar_id' => '1970124', 'city' => 'Москва', 'postal_code' => '101000'];
        self::assertSame($address, (new FiasAddress($address))->data);
    }

    public function testRejectsOsmFieldsInAnOtherwiseValidAddress(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FiasAddress(['source' => 'fias', 'fias_id' => '00000000-0000-4000-8000-000000000001', 'osm_id' => '1']);
    }

    public function testEnforcesTerminalStageAndCompanyLinkAndShareInvariants(): void
    {
        StageRule::assertValid(['semantics' => 'won', 'win_probability' => 100, 'default_forecast_category' => 'closed_won']);
        StageRule::assertValid(['semantics' => 'lost', 'win_probability' => 0, 'default_forecast_category' => 'omitted']);
        CompanyLinkRule::assertValid(['started_at' => '2026-01-01', 'ended_at' => '2026-01-01']);
        EntityShareRule::assertGrant('comp-a', 'comp-b', 'company', 'read');

        $invalid = [
            static fn () => StageRule::assertValid(['semantics' => 'won', 'win_probability' => 80, 'default_forecast_category' => 'closed_won']),
            static fn () => StageRule::assertValid(['semantics' => 'lost', 'win_probability' => 10, 'default_forecast_category' => 'omitted']),
            static fn () => CompanyLinkRule::assertValid(['started_at' => '2026-02-01', 'ended_at' => '2026-01-01']),
            static fn () => EntityShareRule::assertGrant('comp-a', 'comp-a', 'company', 'read'),
        ];
        foreach ($invalid as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
