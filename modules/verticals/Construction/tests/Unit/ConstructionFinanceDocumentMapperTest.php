<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Services\FinanceDocumentOutboxBridge;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentKind;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Verticals\Construction\Application\Services\ConstructionFinanceDocumentMapper;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Line;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\KsDocumentStatus;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
require_once $repoRoot.'/packages/kernel/src/Identifiers/UuidV7.php';
require_once $repoRoot.'/packages/kernel/src/Json/JsonObject.php';
require_once $repoRoot.'/packages/kernel/src/Json/DuplicateJsonKeyException.php';
require_once $repoRoot.'/packages/kernel/src/Json/StreamingJsonLexer.php';
require_once $repoRoot.'/packages/kernel/src/Json/JcsCanonicalizer.php';
require_once $repoRoot.'/packages/kernel/src/Json/JcsDigest.php';
require_once $repoRoot.'/packages/kernel/src/Events/EventEnvelope.php';
require_once $repoRoot.'/packages/kernel/src/Problem/ProblemCategory.php';
require_once $repoRoot.'/packages/kernel/src/Problem/FieldViolation.php';
require_once $repoRoot.'/packages/kernel/src/Problem/DomainProblem.php';
require_once $repoRoot.'/packages/sdk/src/ValueObjects/UuidV7.php';
require_once $repoRoot.'/packages/sdk/src/Entity/EntityTypeKey.php';
require_once $repoRoot.'/packages/sdk/src/Entity/EntityRef.php';
require_once $repoRoot.'/packages/sdk/src/Events/Finance/FinanceDocumentKind.php';
require_once $repoRoot.'/packages/sdk/src/Events/Finance/VatRateCode.php';
require_once $repoRoot.'/packages/sdk/src/Events/Finance/FinanceDocumentLineV1.php';
require_once $repoRoot.'/packages/sdk/src/Events/Finance/FinanceDocumentReadyV1.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Application/Services/FinanceDocumentOutboxBridge.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/ValueObjects/KsDocumentStatus.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/Entities/Ks2Act.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/Entities/Ks2Line.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Application/Services/ConstructionFinanceDocumentMapper.php';

final class ConstructionFinanceDocumentMapperTest extends TestCase
{
    #[Test]
    public function mapsKs2ActToValidFinanceDocumentReadyV1AndOutboxEnvelope(): void
    {
        $now = new DateTimeImmutable('2026-10-15T10:00:00Z', new DateTimeZone('UTC'));
        $act = new Ks2Act(
            id: '0194f3a0-0902-7000-8000-000000000101',
            accountId: '0194f3a0-0902-7000-8000-000000000102',
            companyId: '0194f3a0-0902-7000-8000-000000000103',
            siteId: '0194f3a0-0902-7000-8000-000000000104',
            estimateId: '0194f3a0-0902-7000-8000-000000000105',
            actNumber: 'KS2-2026-001',
            revisionNo: 1,
            supersedesKs2Id: null,
            accountingDirection: 'receivable_sale',
            counterpartyCompanyId: '0194f3a0-0902-7000-8000-000000000106',
            periodStart: new DateTimeImmutable('2026-10-01', new DateTimeZone('UTC')),
            periodEnd: new DateTimeImmutable('2026-10-15', new DateTimeZone('UTC')),
            actDate: new DateTimeImmutable('2026-10-15', new DateTimeZone('UTC')),
            status: KsDocumentStatus::InApproval,
            totalNetMinor: 100_000_00,
            vatRateCode: VatRateCode::Vat22,
            totalVatMinor: 22_000_00,
            totalGrossMinor: 122_000_00,
            currency: 'RUB',
            edoFormatCode: 'fns_691_ks2',
            edoPackageId: null,
            signedXmlFileId: null,
            pdfFileId: null,
            documentJcsSha256: null,
            financeOperationId: null,
            statutoryHoldUntil: null,
            createdBy: '0194f3a0-0902-7000-8000-000000000107',
            finalizedBy: null,
            finalizedAt: null,
            createdAt: $now,
            updatedAt: $now,
        );

        $lines = [
            new Ks2Line(
                id: '0194f3a0-0902-7000-8000-000000000110',
                accountId: $act->accountId,
                companyId: $act->companyId,
                ks2ActId: $act->id,
                estimateItemId: '0194f3a0-0902-7000-8000-000000000111',
                lineNo: 1,
                normativeCode: 'ГЭСН06-01-001-01',
                workName: 'Foundation slab concreting',
                okeiUnitCode: '113',
                quantityFixed6: '100.000000',
                unitPriceNetMinor: 1000_00,
                lineNetMinor: 100_000_00,
                lineVatMinor: 22_000_00,
                lineGrossMinor: 122_000_00,
            ),
        ];

        $mapper = new ConstructionFinanceDocumentMapper();
        $doc = $mapper->mapKs2Act(
            act: $act,
            lines: $lines,
            operationId: '0194f3a0-0902-7000-8000-000000000120',
            idempotencyKey: 'ks2-finalize-001',
            counterpartyInn: '7701234567',
            counterpartyKpp: '770101001',
        );

        self::assertSame(FinanceDocumentKind::Ks2Act, $doc->documentKind);
        self::assertSame('construction', $doc->sourceModuleSlug);
        self::assertSame('receivable_sale', $doc->accountingDirection);
        self::assertSame(122_000_00, $doc->totalGrossMinor);

        /** @var list<EventEnvelope> $dispatched */
        $dispatched = [];
        $bridge = new FinanceDocumentOutboxBridge(
            outboxWriter: static function (EventEnvelope $env) use (&$dispatched): void {
                $dispatched[] = $env;
            },
        );
        $envelope = $bridge->publish(
            $doc,
            $now,
            '0194f3a0-0902-7000-8000-000000000107',
            '0194f3a0-0902-7000-8000-000000000108',
        );

        self::assertCount(1, $dispatched);
        self::assertSame(FinanceDocumentReadyV1::EVENT_TYPE, $envelope->eventType);
        self::assertSame(122_000_00, $envelope->payload['total_gross_minor']);
    }

    #[Test]
    public function rejectsEmptyLinesOnFinanceMapping(): void
    {
        $now = new DateTimeImmutable('2026-10-15T10:00:00Z', new DateTimeZone('UTC'));
        $act = new Ks2Act(
            id: '0194f3a0-0902-7000-8000-000000000101',
            accountId: '0194f3a0-0902-7000-8000-000000000102',
            companyId: '0194f3a0-0902-7000-8000-000000000103',
            siteId: '0194f3a0-0902-7000-8000-000000000104',
            estimateId: '0194f3a0-0902-7000-8000-000000000105',
            actNumber: 'KS2-2026-002',
            revisionNo: 1,
            supersedesKs2Id: null,
            accountingDirection: 'payable_purchase',
            counterpartyCompanyId: '0194f3a0-0902-7000-8000-000000000106',
            periodStart: $now,
            periodEnd: $now,
            actDate: $now,
            status: KsDocumentStatus::Draft,
            totalNetMinor: 0,
            vatRateCode: VatRateCode::Vat22,
            totalVatMinor: 0,
            totalGrossMinor: 0,
            currency: 'RUB',
            edoFormatCode: 'fns_691_ks2',
            edoPackageId: null,
            signedXmlFileId: null,
            pdfFileId: null,
            documentJcsSha256: null,
            financeOperationId: null,
            statutoryHoldUntil: null,
            createdBy: '0194f3a0-0902-7000-8000-000000000107',
            finalizedBy: null,
            finalizedAt: null,
            createdAt: $now,
            updatedAt: $now,
        );

        $mapper = new ConstructionFinanceDocumentMapper();

        try {
            $_res = $mapper->mapKs2Act(
                act: $act,
                lines: [],
                operationId: '0194f3a0-0902-7000-8000-000000000120',
                idempotencyKey: 'ks2-finalize-002',
                counterpartyInn: '7701234567',
            );
            self::fail('Expected DomainProblem on empty KS-2 lines.');
        } catch (DomainProblem $problem) {
            self::assertSame('construction.ks2_empty_lines', $problem->errorCode);
        }
    }
}
