<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaOutboxDispatcher;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentKind;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Verticals\Construction\Application\Services\ConstructionFinanceDocumentMapper;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Line;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\KsDocumentStatus;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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
require_once $repoRoot.'/packages/sdk/src/Attributes/ExposeWire.php';
require_once $repoRoot.'/packages/sdk/src/Events/Finance/FinanceDocumentKind.php';
require_once $repoRoot.'/packages/sdk/src/Events/Finance/VatRateCode.php';
require_once $repoRoot.'/packages/sdk/src/Events/Finance/FinanceDocumentLineV1.php';
require_once $repoRoot.'/packages/sdk/src/Events/Finance/FinanceDocumentReadyV1.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaOutboxDispatcher.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/ValueObjects/KsDocumentStatus.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/Entities/Ks2Act.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/Entities/Ks2Line.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Application/Services/ConstructionFinanceDocumentMapper.php';

/**
 * C68a contract regression suite (Z308):
 * - Validates contracts/crm/aifina/ks2-package-receipt.v2.schema.json and examples.json.
 * - Verifies live ConstructionFinanceDocumentMapper and AiFinaOutboxDispatcher::computeDeterministicIdempotencyKey
 *   produce matching revision, supersedes, documentKind, and outbox keys for rev 2 and rev 3 of one stage.
 * - Verifies single-recipient retry rule, secondary channel reconcile-only rule, UI tab read-only rule,
 *   stale rev 2 reply isolation against rev 3, and explicit rejection of v1 stage-only envelopes.
 *
 * Explicit neighbor stubs:
 * - Static JSON samples in ks2-package-receipt.v2.examples.json represent Aifina writer responses
 *   (Aifina adapter implementation is verified separately in C68b/C68c/C68d/C68e).
 */
final class Ks2PackageReceiptV2ContractTest extends TestCase
{
    private const string SCHEMA_REL = '/contracts/crm/aifina/ks2-package-receipt.v2.schema.json';
    private const string EXAMPLES_REL = '/contracts/crm/aifina/ks2-package-receipt.v2.examples.json';
    private const string ACCOUNT_ID = '0195a000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '0195a000-0000-7000-8000-000000000002';
    private const string SITE_ID = '0195a000-0000-7000-8000-000000000010';
    private const string ESTIMATE_ID = '0195a000-0000-7000-8000-000000000011';
    private const string REV1_ID = '0195a000-0000-7000-8000-000000000201';
    private const string REV2_ID = '0195a000-0000-7000-8000-000000000202';
    private const string REV3_ID = '0195a000-0000-7000-8000-000000000203';

    #[Test]
    public function schema_and_positive_samples_pass_jcs_and_contract_rules(): void
    {
        $schema = $this->loadJson(self::SCHEMA_REL);
        $examples = $this->loadJson(self::EXAMPLES_REL);

        self::assertSame('https://json-schema.org/draft/2020-12/schema', $schema['$schema']);
        self::assertSame('urn:flexcrm:crm:aifina.ks2_package_receipt.v2', $schema['$id']);
        self::assertCount(3, $examples['compatibilityMatrix']);
        self::assertGreaterThanOrEqual(10, count($examples['fieldOwners']));

        $canonicalizer = new JcsCanonicalizer();
        foreach ($examples['positive'] as $sample) {
            /** @var array<string, mixed> $payload */
            $payload = $sample['payload'];
            $canonical = $canonicalizer->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR), true);
            self::assertNotSame('', $canonical);
            self::assertNull(
                $this->validateContractPayload($payload, $canonicalizer),
                sprintf('Positive sample "%s" must satisfy contract v2 rules.', $sample['name']),
            );
        }
    }

    #[Test]
    public function negative_samples_fail_with_expected_violations(): void
    {
        $examples = $this->loadJson(self::EXAMPLES_REL);
        $canonicalizer = new JcsCanonicalizer();

        foreach ($examples['negative'] as $sample) {
            /** @var array<string, mixed> $payload */
            $payload = $sample['payload'];
            $expected = (string) $sample['expectedViolation'];
            $actual = $this->validateContractPayload($payload, $canonicalizer);
            self::assertSame(
                $expected,
                $actual,
                sprintf('Negative sample "%s" failed with unexpected violation.', $sample['name']),
            );
        }
    }

    #[Test]
    public function z308_two_revisions_single_recipient_and_stale_reply_isolation(): void
    {
        $byName = $this->positiveByName();
        $rev2Cmd = $byName['Z308_rev2_command_accepted'];
        $rev2Evt = $byName['Z308_rev2_event_reconcile_only'];
        $rev2Retry = $byName['Z308_rev2_manual_retry_replayed'];
        $rev3View = $byName['Z308_rev3_same_stage_distinct_basis'];

        // Same stageNumber, different revisions => strictly different basisKeySha256
        self::assertSame($rev2Cmd['basis']['stageNumber'], $rev3View['basis']['stageNumber']);
        self::assertNotSame($rev2Cmd['basisKeySha256'], $rev3View['basisKeySha256']);
        self::assertSame(self::REV2_ID, $rev3View['correlation']['supersedesKs2Id']);

        // Event + manual retry for rev 2 share 1 basis, 1 recipient, 1 receipt, and total effectsCreated == 1
        self::assertSame($rev2Cmd['basisKeySha256'], $rev2Evt['basisKeySha256']);
        self::assertSame($rev2Cmd['basisKeySha256'], $rev2Retry['basisKeySha256']);
        self::assertSame($rev2Cmd['delivery']['singleRecipient'], $rev2Evt['delivery']['singleRecipient']);
        self::assertSame($rev2Cmd['delivery']['singleRecipient'], $rev2Retry['delivery']['singleRecipient']);
        self::assertSame($rev2Cmd['receipt']['cmdReceiptId'], $rev2Evt['receipt']['cmdReceiptId']);
        self::assertSame($rev2Cmd['receipt']['cmdReceiptId'], $rev2Retry['receipt']['cmdReceiptId']);
        self::assertSame($rev2Cmd['receipt']['targetDocId'], $rev2Evt['receipt']['targetDocId']);
        $totalEffectsRev2 = $rev2Cmd['receipt']['effectsCreated']
            + $rev2Evt['receipt']['effectsCreated']
            + $rev2Retry['receipt']['effectsCreated'];
        self::assertSame(1, $totalEffectsRev2);

        // UI tab on rev 3 has 0 writes and stale rev 2 reply is rejected by basis/revision guard
        self::assertSame('ui_tab_read', $rev3View['delivery']['inboundChannel']);
        self::assertSame('read_only', $rev3View['delivery']['mode']);
        self::assertSame(0, $rev3View['receipt']['effectsCreated']);
        self::assertSame('pending', $rev3View['receipt']['state']);
        self::assertFalse($this->canApplyReceiptToSelection($rev3View['basis'], $rev2Cmd['receipt']));
        self::assertTrue($this->canApplyReceiptToSelection($rev2Cmd['basis'], $rev2Cmd['receipt']));
    }

    #[Test]
    public function live_mapper_and_outbox_keys_align_with_contract_examples(): void
    {
        $byName = $this->positiveByName();
        $mapper = new ConstructionFinanceDocumentMapper();

        foreach ([
            ['id' => self::REV2_ID, 'rev' => 2, 'prev' => self::REV1_ID, 'net' => 1_000_000_000, 'vat' => 220_000_000, 'gross' => 1_220_000_000, 'sample' => $byName['Z308_rev2_command_accepted']],
            ['id' => self::REV3_ID, 'rev' => 3, 'prev' => self::REV2_ID, 'net' => 1_100_000_000, 'vat' => 242_000_000, 'gross' => 1_342_000_000, 'sample' => $byName['Z308_rev3_same_stage_distinct_basis']],
        ] as $case) {
            $now = new DateTimeImmutable('2026-10-15T10:00:00Z', new DateTimeZone('UTC'));
            $act = new Ks2Act(
                id: $case['id'],
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                siteId: self::SITE_ID,
                estimateId: self::ESTIMATE_ID,
                actNumber: 'KS2-2026-001',
                revisionNo: $case['rev'],
                supersedesKs2Id: $case['prev'],
                accountingDirection: 'receivable_sale',
                counterpartyCompanyId: '0195a000-0000-7000-8000-000000000099',
                periodStart: $now,
                periodEnd: $now,
                actDate: $now,
                status: KsDocumentStatus::InApproval,
                totalNetMinor: $case['net'],
                vatRateCode: VatRateCode::Vat22,
                totalVatMinor: $case['vat'],
                totalGrossMinor: $case['gross'],
                currency: 'RUB',
                edoFormatCode: 'fns_691_ks2',
                edoPackageId: null,
                signedXmlFileId: null,
                pdfFileId: null,
                documentJcsSha256: null,
                financeOperationId: null,
                statutoryHoldUntil: null,
                createdBy: '0195a000-0000-7000-8000-000000000050',
                finalizedBy: null,
                finalizedAt: null,
                createdAt: $now,
                updatedAt: $now,
            );
            $lines = [
                new Ks2Line(
                    id: '0195a000-0000-7000-8000-000000000501',
                    accountId: self::ACCOUNT_ID,
                    companyId: self::COMPANY_ID,
                    ks2ActId: $case['id'],
                    estimateItemId: '0195a000-0000-7000-8000-000000000502',
                    lineNo: 1,
                    normativeCode: 'ГЭСН06-01-001-01',
                    workName: 'Stage 1 slab work',
                    okeiUnitCode: '113',
                    quantityFixed6: '1.000000',
                    unitPriceNetMinor: $case['net'],
                    lineNetMinor: $case['net'],
                    lineVatMinor: $case['vat'],
                    lineGrossMinor: $case['gross'],
                ),
            ];
            $finalizationKey = 'ks2-finalize:'.$case['id'].':rev'.$case['rev'];
            $doc = $mapper->mapKs2Act(
                act: $act,
                lines: $lines,
                operationId: '0195a000-0000-7000-8000-000000000302',
                idempotencyKey: $finalizationKey,
                counterpartyInn: '7701234567',
            );
            $outboxKey = AiFinaOutboxDispatcher::computeDeterministicIdempotencyKey(
                accountId: $doc->accountId,
                companyId: $doc->companyId,
                sourceEntityRef: $doc->sourceEntityRef->type->value.':'.$doc->sourceEntityRef->id->value,
                documentRevision: $doc->documentRevision,
                documentKind: $doc->documentKind->value,
            );

            self::assertSame(FinanceDocumentKind::Ks2Act, $doc->documentKind);
            self::assertSame($case['rev'], $doc->documentRevision);
            self::assertSame('urn:flex:entity:construction.ks2_act:'.$case['prev'], $doc->supersedesEntityRef?->toUrn());
            self::assertSame($case['sample']['correlation']['finalizationKey'], $finalizationKey);
            self::assertSame($case['sample']['correlation']['outboxIdempotencyKey'], $outboxKey);
            self::assertSame('core.finance.document_ready.v1', FinanceDocumentReadyV1::EVENT_TYPE);
        }
    }

    /**
     * @param array<string, mixed> $selectedBasis
     * @param array<string, mixed> $incomingReceipt
     */
    private function canApplyReceiptToSelection(array $selectedBasis, array $incomingReceipt): bool
    {
        return $selectedBasis['ks2ActId'] === $incomingReceipt['ks2ActId']
            && $selectedBasis['revisionNo'] === $incomingReceipt['revisionNo']
            && $incomingReceipt['basisKeySha256'] !== '';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function validateContractPayload(array $payload, JcsCanonicalizer $canonicalizer): ?string
    {
        try {
            $canonicalizer->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR), true);
        } catch (\Throwable) {
            return 'zero_float_violation';
        }

        if (! isset($payload['basis']) || ! is_array($payload['basis'])) {
            return 'missing_ks2_act_identity';
        }
        $basis = $payload['basis'];
        if (! isset($basis['ks2ActId'], $basis['revisionNo'])) {
            return 'missing_ks2_act_identity';
        }

        $computedBasis = hash('sha256', $canonicalizer->canonicalizeValue($basis, true));
        if (! hash_equals($computedBasis, (string) ($payload['basisKeySha256'] ?? ''))) {
            return 'basis_key_sha256_mismatch';
        }

        $corr = $payload['correlation'] ?? [];
        if ($basis['revisionNo'] >= 2 && (! is_string($corr['supersedesKs2Id'] ?? null) || $corr['supersedesKs2Id'] === '')) {
            return 'missing_supersedes_ks2_id';
        }

        $delivery = $payload['delivery'] ?? [];
        $receipt = $payload['receipt'] ?? [];
        if (($delivery['inboundChannel'] ?? '') === 'ui_tab_read' && (($delivery['mode'] ?? '') !== 'read_only' || ($receipt['effectsCreated'] ?? 0) !== 0)) {
            return 'ui_tab_must_be_read_only';
        }
        if (
            in_array($delivery['inboundChannel'] ?? '', ['ks_package_command', 'finance_document_event'], true)
            && ($delivery['inboundChannel'] ?? '') !== ($delivery['designatedChannel'] ?? '')
            && (($delivery['mode'] ?? '') !== 'reconcile_only' || ($receipt['effectsCreated'] ?? 0) !== 0)
        ) {
            return 'secondary_channel_must_reconcile_only';
        }
        if (($receipt['idempotencyReplayed'] ?? false) === true && ($receipt['effectsCreated'] ?? 0) !== 0) {
            return 'replayed_must_have_zero_effects';
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadJson(string $relPath): array
    {
        $path = dirname(__DIR__, 5).$relPath;
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Cannot read '.$path);
        }

        /** @var array<string, mixed> */
        return json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function positiveByName(): array
    {
        $out = [];
        foreach ($this->loadJson(self::EXAMPLES_REL)['positive'] as $sample) {
            $out[$sample['name']] = $sample['payload'];
        }

        return $out;
    }
}
