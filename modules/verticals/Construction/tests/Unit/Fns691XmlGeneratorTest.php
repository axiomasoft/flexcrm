<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Verticals\Construction\Domain\Contracts\Fns691XmlBuilder;
use FlexCrm\Verticals\Construction\Domain\Entities\ConstructionSite;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Line;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\KsDocumentStatus;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\SiteWbsPath;
use FlexCrm\Verticals\Construction\Infrastructure\Edo\Fns691XmlGenerator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
require_once $repoRoot.'/packages/kernel/src/Problem/ProblemCategory.php';
require_once $repoRoot.'/packages/kernel/src/Problem/FieldViolation.php';
require_once $repoRoot.'/packages/kernel/src/Problem/DomainProblem.php';
require_once $repoRoot.'/packages/sdk/src/Events/Finance/VatRateCode.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/ValueObjects/SiteWbsPath.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/ValueObjects/KsDocumentStatus.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/Entities/ConstructionSite.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/Entities/Ks2Act.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/Entities/Ks2Line.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/Contracts/Fns691XmlBuilder.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Infrastructure/Edo/Fns691XmlGenerator.php';

final class Fns691XmlGeneratorTest extends TestCase
{
    #[Test]
    public function producesSchemaCompliant691XmlWithExactMinorSums(): void
    {
        $now = new DateTimeImmutable('2026-10-20T12:00:00Z', new DateTimeZone('UTC'));
        $site = new ConstructionSite(
            id: '0194f3a0-0902-7000-8000-000000000201',
            accountId: '0194f3a0-0902-7000-8000-000000000202',
            companyId: '0194f3a0-0902-7000-8000-000000000203',
            parentSiteId: null,
            wbsPath: SiteWbsPath::fromString('obj_01.bldg_a'),
            code: 'OBJ-01',
            name: 'Residential Tower A',
            siteKind: 'building',
            status: 'active',
            addressText: 'Moscow',
            cadastralNumber: null,
            customerCompanyId: null,
            dealId: null,
            projectSpaceId: null,
            contractBudgetMinor: 10_000_000_00,
            internalCostCapMinor: 8_000_000_00,
            currency: 'RUB',
            plannedStartDate: null,
            plannedEndDate: null,
            ownerUserId: '0194f3a0-0902-7000-8000-000000000204',
            departmentId: null,
            deptPath: null,
            createdAt: $now,
            updatedAt: $now,
        );

        $act = new Ks2Act(
            id: '0194f3a0-0902-7000-8000-000000000205',
            accountId: $site->accountId,
            companyId: $site->companyId,
            siteId: $site->id,
            estimateId: '0194f3a0-0902-7000-8000-000000000206',
            actNumber: 'KS2-691-01',
            revisionNo: 1,
            supersedesKs2Id: null,
            accountingDirection: 'receivable_sale',
            counterpartyCompanyId: '0194f3a0-0902-7000-8000-000000000207',
            periodStart: new DateTimeImmutable('2026-10-01', new DateTimeZone('UTC')),
            periodEnd: new DateTimeImmutable('2026-10-20', new DateTimeZone('UTC')),
            actDate: new DateTimeImmutable('2026-10-20', new DateTimeZone('UTC')),
            status: KsDocumentStatus::AcceptedFinal,
            totalNetMinor: 1000_05,
            vatRateCode: VatRateCode::Vat22,
            totalVatMinor: 220_01,
            totalGrossMinor: 1220_06,
            currency: 'RUB',
            edoFormatCode: 'fns_691_ks2',
            edoPackageId: null,
            signedXmlFileId: null,
            pdfFileId: null,
            documentJcsSha256: str_repeat('a', 64),
            financeOperationId: null,
            statutoryHoldUntil: $now->modify('+5 years'),
            createdBy: $site->ownerUserId,
            finalizedBy: $site->ownerUserId,
            finalizedAt: $now,
            createdAt: $now,
            updatedAt: $now,
        );

        $lines = [
            new Ks2Line(
                id: '0194f3a0-0902-7000-8000-000000000208',
                accountId: $site->accountId,
                companyId: $site->companyId,
                ks2ActId: $act->id,
                estimateItemId: '0194f3a0-0902-7000-8000-000000000209',
                lineNo: 1,
                normativeCode: 'FER-06-01-001',
                workName: 'Concrete pouring',
                okeiUnitCode: '113',
                quantityFixed6: '10.000000',
                unitPriceNetMinor: 100_00,
                lineNetMinor: 1000_05,
                lineVatMinor: 220_01,
                lineGrossMinor: 1220_06,
            ),
        ];

        $generator = new Fns691XmlGenerator();
        self::assertInstanceOf(Fns691XmlBuilder::class, $generator);

        $xml = $generator->buildXml($act, $lines, $site, [
            'seller_inn' => '7701234567',
            'seller_kpp' => '770101001',
            'seller_name' => 'StroyPodryad LLC',
            'buyer_inn' => '7707654321',
            'buyer_kpp' => '770701001',
            'buyer_name' => 'Zakazchik JSC',
            'edo_sender_id' => '2BM-SENDER-01',
            'edo_receiver_id' => '2BM-RECEIVER-01',
        ]);

        $dom = new DOMDocument();
        self::assertTrue($dom->loadXML($xml));
        $root = $dom->documentElement;
        self::assertNotNull($root);
        self::assertSame('Файл', $root->nodeName);
        self::assertSame('5.01', $root->getAttribute('ВерсФорм'));

        $totals = $dom->getElementsByTagName('ВсегоКС2')->item(0);
        self::assertNotNull($totals);
        self::assertSame('1000.05', $totals->getAttribute('СтТовБезНДСВсего'));
        self::assertSame('220.01', $totals->getAttribute('СумНалВсего'));
        self::assertSame('1220.06', $totals->getAttribute('СтТовУчНалВсего'));
    }

    #[Test]
    public function rejectsInvalidCounterpartyInn(): void
    {
        $now = new DateTimeImmutable('2026-10-20T12:00:00Z', new DateTimeZone('UTC'));
        $site = new ConstructionSite(
            id: '0194f3a0-0902-7000-8000-000000000201',
            accountId: '0194f3a0-0902-7000-8000-000000000202',
            companyId: '0194f3a0-0902-7000-8000-000000000203',
            parentSiteId: null,
            wbsPath: SiteWbsPath::fromString('obj_01'),
            code: 'OBJ-01',
            name: 'Site',
            siteKind: 'project_site',
            status: 'active',
            addressText: null,
            cadastralNumber: null,
            customerCompanyId: null,
            dealId: null,
            projectSpaceId: null,
            contractBudgetMinor: 1000,
            internalCostCapMinor: 800,
            currency: 'RUB',
            plannedStartDate: null,
            plannedEndDate: null,
            ownerUserId: '0194f3a0-0902-7000-8000-000000000204',
            departmentId: null,
            deptPath: null,
            createdAt: $now,
            updatedAt: $now,
        );
        $act = new Ks2Act(
            id: '0194f3a0-0902-7000-8000-000000000205',
            accountId: $site->accountId,
            companyId: $site->companyId,
            siteId: $site->id,
            estimateId: '0194f3a0-0902-7000-8000-000000000206',
            actNumber: 'KS2-691-02',
            revisionNo: 1,
            supersedesKs2Id: null,
            accountingDirection: 'receivable_sale',
            counterpartyCompanyId: '0194f3a0-0902-7000-8000-000000000207',
            periodStart: $now,
            periodEnd: $now,
            actDate: $now,
            status: KsDocumentStatus::Draft,
            totalNetMinor: 100,
            vatRateCode: VatRateCode::Vat22,
            totalVatMinor: 22,
            totalGrossMinor: 122,
            currency: 'RUB',
            edoFormatCode: 'fns_691_ks2',
            edoPackageId: null,
            signedXmlFileId: null,
            pdfFileId: null,
            documentJcsSha256: null,
            financeOperationId: null,
            statutoryHoldUntil: null,
            createdBy: $site->ownerUserId,
            finalizedBy: null,
            finalizedAt: null,
            createdAt: $now,
            updatedAt: $now,
        );
        $lines = [
            new Ks2Line(
                id: '0194f3a0-0902-7000-8000-000000000208',
                accountId: $site->accountId,
                companyId: $site->companyId,
                ks2ActId: $act->id,
                estimateItemId: '0194f3a0-0902-7000-8000-000000000209',
                lineNo: 1,
                normativeCode: 'FER-01',
                workName: 'Work',
                okeiUnitCode: '113',
                quantityFixed6: '1.000000',
                unitPriceNetMinor: 100,
                lineNetMinor: 100,
                lineVatMinor: 22,
                lineGrossMinor: 122,
            ),
        ];

        $generator = new Fns691XmlGenerator();

        try {
            $_xml = $generator->buildXml($act, $lines, $site, [
                'seller_inn' => 'BAD_INN',
                'seller_kpp' => null,
                'seller_name' => 'Seller',
                'buyer_inn' => '7707654321',
                'buyer_kpp' => null,
                'buyer_name' => 'Buyer',
                'edo_sender_id' => 'S1',
                'edo_receiver_id' => 'R1',
            ]);
            self::fail('Expected DomainProblem on invalid INN.');
        } catch (DomainProblem $problem) {
            self::assertSame('construction.fns691_invalid_inn', $problem->errorCode);
        }
    }
}
