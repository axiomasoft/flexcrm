<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Tests\Unit;

use DateTimeImmutable;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Entity\EntityRef;
use Flex\Sdk\Entity\EntityTypeKey;
use Flex\Sdk\ModuleContract;
use FlexCrm\Sdk\CellModuleManifest;
use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentKind;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentLineV1;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Sdk\VerticalModuleContract;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class CrmSdkContractsTest extends TestCase
{
    public function testCellModuleManifestExtendsPlatformModuleContract(): void
    {
        $ref = new ReflectionClass(CellModuleManifest::class);
        self::assertTrue($ref->isInterface());
        self::assertTrue($ref->implementsInterface(ModuleContract::class));
        self::assertTrue($ref->hasMethod('cellId'));

        $verticalRef = new ReflectionClass(VerticalModuleContract::class);
        self::assertTrue($verticalRef->implementsInterface(CellModuleManifest::class));
        self::assertTrue($verticalRef->implementsInterface(ModuleContract::class));
    }

    public function testWorkflowEntitlementHasOneKeyAcrossContractsAndPlans(): void
    {
        $catalog = json_decode(
            (string) file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/tariff-catalog.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $guard = new RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS);
        self::assertContains($guard->featureKey, array_column($catalog['features'], 'key'));
        foreach ($catalog['plans'] as $plan) {
            self::assertIsBool($plan['terms'][$guard->featureKey]);
        }
    }

    public function testEntityProfilesValidateInvariants(): void
    {
        $discussion = new DiscussionProfile(enabled: true, autoCreateChannel: true);
        self::assertTrue($discussion->enabled);
        self::assertTrue($discussion->autoCreateChannel);

        $drive = new DriveProfile(enabled: true, profileCode: 'deal_drive', defaultSubfolders: ['contracts', 'acts']);
        self::assertSame(['contracts', 'acts'], $drive->defaultSubfolders);
    }

    public function testFinanceDocumentReadyBalancesTotals(): void
    {
        $line = new FinanceDocumentLineV1(
            lineNo: 1,
            itemCode: 'SKU-1',
            description: 'Work item',
            okeiUnitCode: '796',
            quantityFixed6: '2.000000',
            unitPriceNetMinor: 5000,
            netMinor: 10000,
            vatRateCode: VatRateCode::Vat22,
            vatMinor: 2200,
            grossMinor: 12200,
        );

        $event = new FinanceDocumentReadyV1(
            operationId: '0194f3a1-1000-7000-8000-000000000101',
            idempotencyKey: 'fin-doc-1',
            accountId: '0194f3a0-0002-7000-8000-000000000003',
            companyId: '0194f3a0-0005-7000-8000-000000000006',
            sourceModuleSlug: 'commerce',
            sourceEntityRef: EntityRef::of('commerce.invoice', '0194f3a1-2000-7000-8000-000000000201'),
            documentRevision: 1,
            supersedesEntityRef: null,
            documentKind: FinanceDocumentKind::CommercialInvoice,
            documentNumber: 'INV-001',
            documentDate: new DateTimeImmutable('2026-12-31T00:00:00Z'),
            accountingDirection: 'receivable_sale',
            counterpartyCompanyRef: EntityRef::of('sales.company', '0194f3a1-2000-7000-8000-000000000202'),
            counterpartyInn: '7707083893',
            counterpartyKpp: '773601001',
            currency: 'RUB',
            totalNetMinor: 10000,
            totalVatMinor: 2200,
            totalGrossMinor: 12200,
            lines: [$line],
        );

        $payload = $event->toPayloadArray();
        self::assertSame(FinanceDocumentReadyV1::EVENT_TYPE, $payload['event_type']);
        self::assertSame(12200, $payload['total_gross_minor']);
    }
}
