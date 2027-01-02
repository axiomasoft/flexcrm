<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Contract;

use PHPUnit\Framework\TestCase;

final class AccountingExportOwnershipTest extends TestCase
{
    public function test_billing_export_and_acknowledgement_are_external_to_flexcrm(): void
    {
        $root = dirname(__DIR__, 5);
        $api = json_decode((string) file_get_contents($root.'/contracts/api/v1/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        $central = json_decode((string) file_get_contents($root.'/apps/central/service.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertNotEmpty($api['paths']);
        self::assertContains('/api/v1/billing', $central['rest_prefixes']);
        foreach ([...array_keys($api['paths']), ...$central['rest_prefixes']] as $path) {
            self::assertDoesNotMatchRegularExpression('~^/(?:api/v1/aifina|billium/v1/sellers/[^/]+/accounting)(?:/|$)~', $path);
        }
        self::assertArrayNotHasKey('AccountingFact', $api['components']['schemas']);
        self::assertArrayNotHasKey('Account62Run', $api['components']['schemas']);
        self::assertArrayNotHasKey('AiFinaMutualTLS', $api['components']['securitySchemes']);
        self::assertArrayNotHasKey('AiFinaServiceToken', $api['components']['securitySchemes']);
        self::assertNotContains('cp-aifina', $central['processes']['worker']['queues']);
        self::assertNotContains('cp:aifina:reconcile', $central['processes']['scheduler']['commands']);
        self::assertNotContains('billing.aifina.fact_emitted', $central['provides']['events']);
    }
}
