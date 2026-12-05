<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Services\FinanceDocumentOutboxBridge;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentKind;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentLineV1;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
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

final class FinanceDocumentOutboxBridgeTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0901-7000-8000-000000000021';
    private const string COMPANY_ID = '0194f3a0-0901-7000-8000-000000000022';
    private const string ACTOR_ID = '0194f3a0-0901-7000-8000-000000000023';
    private const string ROLE_ID = '0194f3a0-0901-7000-8000-000000000024';
    private const string OPERATION_ID = '0194f3a0-0901-7000-8000-000000000025';
    private const string SOURCE_DOC_ID = '0194f3a0-0901-7000-8000-000000000026';
    private const string COUNTERPARTY_ID = '0194f3a0-0901-7000-8000-000000000027';

    #[Test]
    public function emitsValidJcsSignedEventOnExactTotals(): void
    {
        /** @var list<EventEnvelope> $dispatched */
        $dispatched = [];
        $bridge = new FinanceDocumentOutboxBridge(
            outboxWriter: static function (EventEnvelope $envelope) use (&$dispatched): void {
                $dispatched[] = $envelope;
            },
        );

        $doc = self::ks2Document();
        $occurredAt = new DateTimeImmutable('2026-09-01T12:00:00Z', new DateTimeZone('UTC'));
        $envelope = $bridge->publish($doc, $occurredAt, self::ACTOR_ID, self::ROLE_ID);

        self::assertCount(1, $dispatched);
        self::assertSame(FinanceDocumentReadyV1::EVENT_TYPE, $envelope->eventType);
        self::assertMatchesRegularExpression('/\Ajcs-sha256-v1:[0-9a-f]{64}\z/', $envelope->payloadSha256);

        $expectedUnsignedJcs = (new JcsCanonicalizer())->canonicalizeValue($doc->toUnsignedDocumentArray(), true);
        self::assertSame(hash('sha256', $expectedUnsignedJcs), $envelope->payload['document_jcs_sha256']);
    }

    #[Test]
    public function validatesCollectionsAndPreservesRelatedReferenceKeys(): void
    {
        $document = self::ks2Document();
        $arguments = get_object_vars($document);
        foreach ([
            [['lines' => []], 'finance.empty_document_lines'],
            [['lines' => [1 => $document->lines[0]]], 'finance.empty_document_lines'],
            [['lines' => ['invalid']], 'finance.invalid_line_item'],
            [['relatedEntityRefs' => [false]], 'finance.invalid_related_entity_ref'],
        ] as [$changes, $expectedError]) {
            try {
                new FinanceDocumentReadyV1(...array_replace($arguments, $changes));
                self::fail('Expected '.$expectedError);
            } catch (DomainProblem $error) {
                self::assertSame($expectedError, $error->errorCode);
            }
        }

        $arguments['relatedEntityRefs'] = ['source' => $document->sourceEntityRef];
        $withReference = new FinanceDocumentReadyV1(...$arguments);
        self::assertSame(['source' => $document->sourceEntityRef->toUrn()], $withReference->toUnsignedDocumentArray()['related_entity_refs']);
    }

    private static function ks2Document(): FinanceDocumentReadyV1
    {
        $line1 = new FinanceDocumentLineV1(
            lineNo: 1,
            itemCode: 'SMR-001',
            description: 'Monolithic foundation slab',
            okeiUnitCode: '113',
            quantityFixed6: '125.500000',
            unitPriceNetMinor: 100_00,
            netMinor: 12_550_00,
            vatRateCode: VatRateCode::Vat22,
            vatMinor: 2_761_00,
            grossMinor: 15_311_00,
        );
        $line2 = new FinanceDocumentLineV1(
            lineNo: 2,
            itemCode: 'SMR-002',
            description: 'Waterproofing membrane',
            okeiUnitCode: '055',
            quantityFixed6: '250.000000',
            unitPriceNetMinor: 40_00,
            netMinor: 10_000_00,
            vatRateCode: VatRateCode::Vat22,
            vatMinor: 2_200_00,
            grossMinor: 12_200_00,
        );

        return new FinanceDocumentReadyV1(
            operationId: self::OPERATION_ID,
            idempotencyKey: hash('sha256', 'ks2-act-rev-1'),
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            sourceModuleSlug: 'construction',
            sourceEntityRef: EntityRef::of('construction.ks2_act', self::SOURCE_DOC_ID),
            documentRevision: 1,
            supersedesEntityRef: null,
            documentKind: FinanceDocumentKind::Ks2Act,
            documentNumber: 'KS2-2026-0042',
            documentDate: new DateTimeImmutable('2026-09-01', new DateTimeZone('UTC')),
            accountingDirection: 'receivable_sale',
            counterpartyCompanyRef: EntityRef::of('sales.company', self::COUNTERPARTY_ID),
            counterpartyInn: '7701234567',
            counterpartyKpp: '770101001',
            currency: 'RUB',
            totalNetMinor: 22_550_00,
            totalVatMinor: 4_961_00,
            totalGrossMinor: 27_511_00,
            lines: [$line1, $line2],
        );
    }

    #[Test]
    public function rejectsOneKopeckTotalMismatchAndDuplicateJsonKeys(): void
    {
        $dispatched = [];
        $bridge = new FinanceDocumentOutboxBridge(
            outboxWriter: static function (EventEnvelope $envelope) use (&$dispatched): void {
                $dispatched[] = $envelope;
            },
        );

        // 1. 1-kopeck line mismatch (`grossMinor = netMinor + vatMinor + 1`)
        try {
            $_badLine = new FinanceDocumentLineV1(
                lineNo: 1,
                itemCode: 'ITEM-1',
                description: 'Service',
                okeiUnitCode: '796',
                quantityFixed6: '1.000000',
                unitPriceNetMinor: 1000,
                netMinor: 1000,
                vatRateCode: VatRateCode::Vat22,
                vatMinor: 220,
                grossMinor: 1221,
            );
            self::fail('Expected 1-kopeck line mismatch rejection.');
        } catch (DomainProblem $e) {
            self::assertSame('finance.document_totals_mismatch', $e->errorCode);
        }

        // 2. 1-kopeck document header mismatch (`totalVatMinor` off by 1 kopeck)
        $validLine = new FinanceDocumentLineV1(
            lineNo: 1,
            itemCode: 'ITEM-1',
            description: 'Service',
            okeiUnitCode: '796',
            quantityFixed6: '1.000000',
            unitPriceNetMinor: 1000,
            netMinor: 1000,
            vatRateCode: VatRateCode::Vat22,
            vatMinor: 220,
            grossMinor: 1220,
        );

        try {
            $_badDoc = new FinanceDocumentReadyV1(
                operationId: self::OPERATION_ID,
                idempotencyKey: 'idem-mismatch',
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                sourceModuleSlug: 'commerce',
                sourceEntityRef: EntityRef::of('commerce.invoice', self::SOURCE_DOC_ID),
                documentRevision: 1,
                supersedesEntityRef: null,
                documentKind: FinanceDocumentKind::CommercialInvoice,
                documentNumber: 'INV-1',
                documentDate: new DateTimeImmutable('2026-09-01', new DateTimeZone('UTC')),
                accountingDirection: 'receivable_sale',
                counterpartyCompanyRef: EntityRef::of('sales.company', self::COUNTERPARTY_ID),
                counterpartyInn: '7701234567',
                counterpartyKpp: null,
                currency: 'RUB',
                totalNetMinor: 1000,
                totalVatMinor: 221,
                totalGrossMinor: 1221,
                lines: [$validLine],
            );
            self::fail('Expected 1-kopeck header mismatch rejection.');
        } catch (DomainProblem $e) {
            self::assertSame('finance.document_totals_mismatch', $e->errorCode);
        }

        // 3. Duplicate JSON keys (S02) rejected before Outbox write
        $duplicateKeyJson = '{"operation_id":"'.self::OPERATION_ID.'","total_net_minor":1000,"total_net_minor":2000}';
        try {
            $_env = $bridge->publishFromRawJson(
                rawJson: $duplicateKeyJson,
                occurredAt: new DateTimeImmutable('2026-09-01T12:00:00Z', new DateTimeZone('UTC')),
                actorId: self::ACTOR_ID,
                activeRoleId: self::ROLE_ID,
            );
            self::fail('Expected duplicate JSON key rejection.');
        } catch (DomainProblem $e) {
            self::assertSame('finance.duplicate_json_key', $e->errorCode);
        }

        // 4. Floating-point JSON number rejected (S02 zero-float)
        $floatJson = '{"operation_id":"'.self::OPERATION_ID.'","total_net_minor":1000.50}';
        try {
            $_env = $bridge->publishFromRawJson(
                rawJson: $floatJson,
                occurredAt: new DateTimeImmutable('2026-09-01T12:00:00Z', new DateTimeZone('UTC')),
                actorId: self::ACTOR_ID,
                activeRoleId: self::ROLE_ID,
            );
            self::fail('Expected float JSON rejection.');
        } catch (DomainProblem $e) {
            self::assertSame('finance.invalid_json_payload', $e->errorCode);
        }

        self::assertSame([], $dispatched, 'Zero events may be written to Outbox on invalid arithmetic or JSON.');
    }
}
