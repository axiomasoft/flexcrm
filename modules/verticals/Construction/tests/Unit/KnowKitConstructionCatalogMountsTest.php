<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Unit;

use FlexCrm\Modules\KnowledgeRag\Infrastructure\Catalogs\ConstructionNormativeMountRegistrar;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 4).'/ai/KnowledgeRag/src/Infrastructure/Catalogs/ConstructionNormativeMountRegistrar.php';

final class KnowKitConstructionCatalogMountsTest extends TestCase
{
    public function testSearchUsesVerifiedCentralPins(): void
    {
        $pins = self::pins();
        $results = (new ConstructionNormativeMountRegistrar())->search('421/пр',
            static fn (string $slot, string $feature): bool => $slot === 'app:construction' && $feature === 'vert.construction.enabled',
            static fn (array $codes): array => array_intersect_key($pins, array_flip($codes)),
            static fn (string $code, array $pin): bool => $pin['manifest_digest'] === $pins[$code]['manifest_digest'],
            static function (string $database, array $mounts, string $query): array {
                self::assertSame('flexcrm_catalogs', $database);
                self::assertSame('421/пр', $query);
                self::assertArrayHasKey('mnt_rf_fsnb2022_gesn', $mounts);
                self::assertArrayHasKey('mnt_rf_421pr_2026', $mounts);
                return [['citation' => '421/пр']];
            });
        self::assertSame([['citation' => '421/пр']], $results);
    }

    public function testDisabledSlotFailsBeforeLoadingMounts(): void
    {
        $this->expectExceptionMessage('Construction catalogs are unavailable.');
        (new ConstructionNormativeMountRegistrar())->search('421/пр', static fn () => false,
            static fn () => self::fail('Mounts were loaded.'), static fn () => false, static fn () => []);
    }

    public function testDigestMismatchPreventsCentralSearch(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Normative catalog manifest verification failed.');
        (new ConstructionNormativeMountRegistrar())->search('421/пр', static fn () => true,
            self::pins(...), static fn () => false, static fn () => self::fail('Unverified catalog was queried.'));
    }

    private static function pins(): array
    {
        return array_fill_keys(ConstructionNormativeMountRegistrar::CODES, [
            'remote_catalog_tenant_ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'remote_catalog_kb_ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAW',
            'pinned_snapshot_ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAX', 'manifest_digest' => str_repeat('a', 64),
            'state' => 'active',
        ]);
    }
}
