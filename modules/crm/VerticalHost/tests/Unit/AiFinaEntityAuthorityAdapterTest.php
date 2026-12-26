<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\ExternalEntityLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\ExternalEntityLink;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaEntityAuthorityAdapter;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Sdk\Entity\EntityAccessRequestItem;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AiFinaEntityAuthorityAdapterTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_A = '01960000-0000-7000-8000-000000000201';
    private const string COMPANY_B = '01960000-0000-7000-8000-000000000202';
    private const string OWNER_ID = '01960000-0000-7000-8000-000000000001';
    private const string ACCOUNTANT_ID = '01960000-0000-7000-8000-000000000777';
    private const string ROLE_ID = '01960000-0000-7000-8000-000000000901';
    private const string INVOICE_A_ID = '01960000-0000-7000-8000-000000001001';
    private const string INVOICE_B_ID = '01960000-0000-7000-8000-000000002002';
    private const string MISSING_ID = '01960000-0000-7000-8000-000000009999';
    private const string JOURNAL_ID = '01960000-0000-7000-8000-000000003001';
    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    #[Test]
    public function redactedResponsesStripTitleDocNumberAmountDateAndDeeplinkAcrossBatchAndSummaries(): void
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));
        $repo = $this->makeLinksRepo($now);
        $adapter = new AiFinaEntityAuthorityAdapter(
            links: $repo,
            poolOwnerContact: 'pool-owner@example.invalid',
        );

        $invoiceARef = EntityRef::of('aifina.invoice', self::INVOICE_A_ID);
        $invoiceBRef = EntityRef::of('aifina.invoice', self::INVOICE_B_ID);
        $missingRef = EntityRef::of('aifina.invoice', self::MISSING_ID);
        $journalRef = EntityRef::of('aifina.posting_journal', self::JOURNAL_ID);

        // Z257: Account owner WITHOUT personal accounting seat searches invoice #184.
        $ownerNoSeat = $this->makeContext(self::OWNER_ID, ['plan:base'], [self::COMPANY_A], 4);
        $batch = $adapter->resolveSummaryBatch(
            refs: [$invoiceARef, $invoiceBRef, $missingRef, $journalRef],
            ctx: $ownerNoSeat,
            activeCapabilities: ['sales.deals.read'],
        );

        $invAKey = 'aifina.invoice:'.self::INVOICE_A_ID;
        $invBKey = 'aifina.invoice:'.self::INVOICE_B_ID;
        $missingKey = 'aifina.invoice:'.self::MISSING_ID;
        $journalKey = 'aifina.posting_journal:'.self::JOURNAL_ID;

        self::assertSame('redacted_badge', $batch[$invAKey]['status']);
        self::assertTrue($batch[$invAKey]['visible']);
        self::assertTrue($batch[$invAKey]['redacted']);
        self::assertNull($batch[$invAKey]['amount']);

        $redactedSummary = $batch[$invAKey]['summary'];
        self::assertIsArray($redactedSummary);
        self::assertSame('accounting_restricted', $redactedSummary['status']);
        self::assertSame('accounting_restricted', $redactedSummary['badge_kind']);
        self::assertSame('pool-owner@example.invalid', $redactedSummary['pool_owner_contact']);
        self::assertNull($redactedSummary['amount']);
        self::assertTrue($redactedSummary['redacted']);

        foreach (['title', 'doc_number', 'doc_date', 'external_status', 'total_net_minor', 'total_vat_minor', 'total_gross_minor', 'currency', 'accounting_account_code', 'deeplink_placement'] as $forbiddenKey) {
            self::assertArrayNotHasKey($forbiddenKey, $redactedSummary);
        }
        $encodedBatch = json_encode($batch[$invAKey], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('184', $encodedBatch);
        self::assertStringNotContainsString('250000', $encodedBatch);
        self::assertStringNotContainsString('RUB', $encodedBatch);
        self::assertStringNotContainsString('2026-12-16', $encodedBatch);
        self::assertStringNotContainsString('aifina_deal_postings_tab', $encodedBatch);

        // Foreign company B (same doc number #184) and missing UUID are indistinguishable.
        self::assertSame('not_found', $batch[$invBKey]['status']);
        self::assertSame('not_found', $batch[$missingKey]['status']);
        self::assertSame('not_found', $batch[$journalKey]['status']);
        self::assertFalse($batch[$invBKey]['visible']);
        self::assertFalse($batch[$missingKey]['visible']);
        self::assertFalse($batch[$journalKey]['visible']);

        // summaries() applies the exact same non-leaking policy.
        $summaries = $adapter->summaries(
            refs: [$invoiceARef, $invoiceBRef, $missingRef, $journalRef],
            ctx: $ownerNoSeat,
            activeCapabilities: ['sales.deals.read'],
        );
        self::assertCount(1, $summaries);
        $summaryItem = $summaries[$invoiceARef->toUrn()];
        self::assertTrue($summaryItem->redactedBadge);
        self::assertSame(AiFinaEntityAuthorityAdapter::REDACTED_BADGE_LABEL, $summaryItem->title);
        self::assertNull($summaryItem->subtitle);
        self::assertNull($summaryItem->statusBadge);
        self::assertSame(AiFinaEntityAuthorityAdapter::REDACTED_UPDATED_AT_ISO, $summaryItem->updatedAtIso);
        self::assertStringNotContainsString('184', $summaryItem->title);
        self::assertStringNotContainsString('iFina', $summaryItem->title);
        self::assertArrayNotHasKey($invoiceBRef->toUrn(), $summaries);
        self::assertArrayNotHasKey($missingRef->toUrn(), $summaries);
        self::assertArrayNotHasKey($journalRef->toUrn(), $summaries);

        // resolveAccess() denies entry without seat.
        $access = $adapter->resolveAccess(
            items: [new EntityAccessRequestItem($invoiceARef->type, $invoiceARef->id)],
            ctx: $ownerNoSeat,
            activeCapabilities: ['aifina.reconciliation.read'],
        );
        self::assertFalse($access[$invoiceARef->toUrn()]->visible);
        self::assertSame([], $access[$invoiceARef->toUrn()]->allowedActions);
    }

    #[Test]
    public function z261HidesExistenceWithoutStatusPermissionAndReevaluatesOnNewAuthorizedRequest(): void
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));
        $repo = $this->makeLinksRepo($now);
        $strictAdapter = new AiFinaEntityAuthorityAdapter(
            links: $repo,
            poolOwnerContact: 'pool-owner@example.invalid',
            allowRedactedBadgeWithoutSeat: false,
        );

        $invoiceARef = EntityRef::of('aifina.invoice', self::INVOICE_A_ID);
        $invoiceBRef = EntityRef::of('aifina.invoice', self::INVOICE_B_ID);
        $missingRef = EntityRef::of('aifina.invoice', self::MISSING_ID);

        // Branch 1 (Z261): owner has aifina.ledger.read + seat, but NO doc.primary.read / aifina.reconciliation.read.
        $ownerLedgerOnly = $this->makeContext(self::OWNER_ID, ['plan:base', 'app:accounting'], [self::COMPANY_A], 4);

        $strictBatch = $strictAdapter->resolveSummaryBatch(
            refs: [$invoiceARef, $invoiceBRef, $missingRef],
            ctx: $ownerLedgerOnly,
            activeCapabilities: ['aifina.ledger.read'],
        );
        $strictSummaries = $strictAdapter->summaries(
            refs: [$invoiceARef, $invoiceBRef, $missingRef],
            ctx: $ownerLedgerOnly,
            activeCapabilities: ['aifina.ledger.read'],
        );
        $strictExists = $strictAdapter->exists(
            refs: [$invoiceARef, $invoiceBRef, $missingRef],
            ctx: $ownerLedgerOnly,
            activeCapabilities: ['aifina.ledger.read'],
        );

        // Existing unauthorized target, foreign target, and nonexistent target are completely indistinguishable.
        self::assertSame('not_found', $strictBatch['aifina.invoice:'.self::INVOICE_A_ID]['status']);
        self::assertSame('not_found', $strictBatch['aifina.invoice:'.self::INVOICE_B_ID]['status']);
        self::assertSame('not_found', $strictBatch['aifina.invoice:'.self::MISSING_ID]['status']);
        self::assertSame([], $strictSummaries);
        self::assertSame([
            $invoiceARef->toUrn() => false,
            $invoiceBRef->toUrn() => false,
            $missingRef->toUrn() => false,
        ], $strictExists);

        // Same behavior via redactedStatusAuthorizer callback denying status visibility.
        $callbackAdapter = new AiFinaEntityAuthorityAdapter(
            links: $repo,
            poolOwnerContact: 'pool-owner@example.invalid',
            redactedStatusAuthorizer: static fn (): bool => false,
        );
        self::assertSame(
            [
                $invoiceARef->toUrn() => false,
                $invoiceBRef->toUrn() => false,
                $missingRef->toUrn() => false,
            ],
            $callbackAdapter->exists([$invoiceARef, $invoiceBRef, $missingRef], $ownerLedgerOnly, ['aifina.ledger.read']),
        );
        self::assertSame(
            [],
            $callbackAdapter->summaries([$invoiceARef, $invoiceBRef, $missingRef], $ownerLedgerOnly, ['aifina.ledger.read']),
        );

        // Branch 1 with contact-only redacted status enabled: returns contact without amount/title/doc_number.
        $contactAdapter = new AiFinaEntityAuthorityAdapter(
            links: $repo,
            poolOwnerContact: 'pool-owner@example.invalid',
            redactedStatusAuthorizer: static fn (OperationContext $c, string $type): bool => $type === 'aifina.invoice',
        );
        $contactBatch = $contactAdapter->resolveSummaryBatch(
            refs: [$invoiceARef],
            ctx: $ownerLedgerOnly,
            activeCapabilities: ['aifina.ledger.read'],
        );
        self::assertSame('redacted_badge', $contactBatch['aifina.invoice:'.self::INVOICE_A_ID]['status']);
        self::assertSame('pool-owner@example.invalid', $contactBatch['aifina.invoice:'.self::INVOICE_A_ID]['summary']['pool_owner_contact']);
        self::assertNull($contactBatch['aifina.invoice:'.self::INVOICE_A_ID]['summary']['amount']);
        self::assertArrayNotHasKey('title', $contactBatch['aifina.invoice:'.self::INVOICE_A_ID]['summary']);

        // Branch 2 (Z261): Accountant WITH seat + aifina.reconciliation.read issues a NEW request (policyEpoch=5).
        // Only permitted Company A invoice is returned; hidden Company B invoice remains indistinguishable from missing.
        $accountantCtx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting'], [self::COMPANY_A], 5);
        $okBatch = $strictAdapter->resolveSummaryBatch(
            refs: [$invoiceARef, $invoiceBRef, $missingRef],
            ctx: $accountantCtx,
            activeCapabilities: ['aifina.ledger.read', 'aifina.reconciliation.read'],
        );
        self::assertSame('ok', $okBatch['aifina.invoice:'.self::INVOICE_A_ID]['status']);
        self::assertSame(250000, $okBatch['aifina.invoice:'.self::INVOICE_A_ID]['summary']['total_gross_minor']);
        self::assertSame('184', $okBatch['aifina.invoice:'.self::INVOICE_A_ID]['summary']['doc_number']);
        self::assertSame('2026-12-16', $okBatch['aifina.invoice:'.self::INVOICE_A_ID]['summary']['doc_date']);
        self::assertSame('not_found', $okBatch['aifina.invoice:'.self::INVOICE_B_ID]['status']);
        self::assertSame('not_found', $okBatch['aifina.invoice:'.self::MISSING_ID]['status']);

        $okSummaries = $strictAdapter->summaries(
            refs: [$invoiceARef, $invoiceBRef, $missingRef],
            ctx: $accountantCtx,
            activeCapabilities: ['aifina.ledger.read', 'aifina.reconciliation.read'],
        );
        self::assertCount(1, $okSummaries);
        self::assertFalse($okSummaries[$invoiceARef->toUrn()]->redactedBadge);
        self::assertSame('250000 RUB', $okSummaries[$invoiceARef->toUrn()]->subtitle);
        self::assertSame(5, $okSummaries[$invoiceARef->toUrn()]->aclVersion);

        $okExists = $strictAdapter->exists(
            refs: [$invoiceARef, $invoiceBRef, $missingRef],
            ctx: $accountantCtx,
            activeCapabilities: ['aifina.ledger.read', 'aifina.reconciliation.read'],
        );
        self::assertSame([
            $invoiceARef->toUrn() => true,
            $invoiceBRef->toUrn() => false,
            $missingRef->toUrn() => false,
        ], $okExists);
    }

    #[Test]
    public function z270RemovesReconciliationFallbackAndValidatesDeeplinkUnderV1Adapter(): void
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));
        $dealInvId = '01960000-0000-7000-8000-000000004001';
        $companyInvId = '01960000-0000-7000-8000-000000004002';
        $ks2InvId = '01960000-0000-7000-8000-000000004003';
        $unknownInvId = '01960000-0000-7000-8000-000000004004';
        $malformedInvId = '01960000-0000-7000-8000-000000004005';

        $links = [
            $this->makeLink($now, '01960000-0000-7000-8000-00000000cc01', $dealInvId, 'sales.deal:01960000-0000-7000-8000-000000000555'),
            $this->makeLink($now, '01960000-0000-7000-8000-00000000cc02', $companyInvId, 'sales.company:01960000-0000-7000-8000-000000000201'),
            $this->makeLink($now, '01960000-0000-7000-8000-00000000cc03', $ks2InvId, 'construction.ks2_act:01960000-0000-7000-8000-000000000444'),
            $this->makeLink($now, '01960000-0000-7000-8000-00000000cc04', $unknownInvId, 'unknown.entity:01960000-0000-7000-8000-000000000999'),
            $this->makeLink($now, '01960000-0000-7000-8000-00000000cc05', $malformedInvId, 'invalid_without_colon'),
        ];
        $repo = $this->makeLinksRepoFromList($links);
        $refs = [
            EntityRef::of('aifina.invoice', $dealInvId),
            EntityRef::of('aifina.invoice', $companyInvId),
            EntityRef::of('aifina.invoice', $ks2InvId),
            EntityRef::of('aifina.invoice', $unknownInvId),
            EntityRef::of('aifina.invoice', $malformedInvId),
        ];

        $accountantCtx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting'], [self::COMPANY_A], 6);

        // 1. Default F1 profile: only sales.deal with aifina.ledger.read gets deeplink_placement.
        //    sales.company, construction.ks2_act, unknown.entity, and malformed ref never route to reconciliation.
        $f1Adapter = new AiFinaEntityAuthorityAdapter(links: $repo);
        $f1Batch = $f1Adapter->resolveSummaryBatch(
            refs: $refs,
            ctx: $accountantCtx,
            activeCapabilities: ['aifina.ledger.read', 'aifina.reconciliation.read'],
        );

        self::assertSame('aifina_deal_postings_tab', $f1Batch['aifina.invoice:'.$dealInvId]['summary']['deeplink_placement']);
        self::assertArrayNotHasKey('deeplink_placement', $f1Batch['aifina.invoice:'.$companyInvId]['summary']);
        self::assertArrayNotHasKey('deeplink_placement', $f1Batch['aifina.invoice:'.$ks2InvId]['summary']);
        self::assertArrayNotHasKey('deeplink_placement', $f1Batch['aifina.invoice:'.$unknownInvId]['summary']);
        self::assertArrayNotHasKey('deeplink_placement', $f1Batch['aifina.invoice:'.$malformedInvId]['summary']);
        self::assertStringNotContainsString('aifina_company_reconciliation_tab', json_encode($f1Batch, JSON_THROW_ON_ERROR));

        // 2. Without aifina.ledger.read, even sales.deal emits no deeplink_placement.
        $noLedgerBatch = $f1Adapter->resolveSummaryBatch(
            refs: [EntityRef::of('aifina.invoice', $dealInvId)],
            ctx: $accountantCtx,
            activeCapabilities: ['aifina.reconciliation.read'],
        );
        self::assertSame('ok', $noLedgerBatch['aifina.invoice:'.$dealInvId]['status']);
        self::assertArrayNotHasKey('deeplink_placement', $noLedgerBatch['aifina.invoice:'.$dealInvId]['summary']);

        // 3. Without C14 seat, no deeplink_placement and no financial leak.
        $noSeatCtx = $this->makeContext(self::OWNER_ID, ['plan:base'], [self::COMPANY_A], 6);
        $noSeatBatch = $f1Adapter->resolveSummaryBatch(
            refs: $refs,
            ctx: $noSeatCtx,
            activeCapabilities: ['aifina.ledger.read', 'aifina.reconciliation.read'],
        );
        foreach ($noSeatBatch as $entry) {
            self::assertArrayNotHasKey('deeplink_placement', $entry['summary']);
        }

        // 4. Separate legacy profile (f1ReadOnlyProfile: false):
        //    - sales.company + aifina.reconciliation.read -> aifina_company_reconciliation_tab
        //    - sales.company + ONLY aifina.ledger.read -> omitted
        //    - unknown.entity / malformed -> STILL omitted (fallback removed everywhere)
        $legacyAdapter = new AiFinaEntityAuthorityAdapter(
            links: $repo,
            f1ReadOnlyProfile: false,
        );
        $legacyFull = $legacyAdapter->resolveSummaryBatch(
            refs: $refs,
            ctx: $accountantCtx,
            activeCapabilities: ['aifina.ledger.read', 'aifina.reconciliation.read'],
        );
        self::assertSame('aifina_deal_postings_tab', $legacyFull['aifina.invoice:'.$dealInvId]['summary']['deeplink_placement']);
        self::assertSame('aifina_company_reconciliation_tab', $legacyFull['aifina.invoice:'.$companyInvId]['summary']['deeplink_placement']);
        self::assertSame('aifina_ks2_accounting_tab', $legacyFull['aifina.invoice:'.$ks2InvId]['summary']['deeplink_placement']);
        self::assertArrayNotHasKey('deeplink_placement', $legacyFull['aifina.invoice:'.$unknownInvId]['summary']);
        self::assertArrayNotHasKey('deeplink_placement', $legacyFull['aifina.invoice:'.$malformedInvId]['summary']);

        $legacyLedgerOnly = $legacyAdapter->resolveSummaryBatch(
            refs: [EntityRef::of('aifina.invoice', $companyInvId)],
            ctx: $accountantCtx,
            activeCapabilities: ['aifina.ledger.read'],
        );
        self::assertArrayNotHasKey('deeplink_placement', $legacyLedgerOnly['aifina.invoice:'.$companyInvId]['summary']);

        // 5. Incompatible adapter version disables deeplink_placement; restoring v1 recovers it.
        $badVersionAdapter = new AiFinaEntityAuthorityAdapter(
            links: $repo,
            adapterVersion: 'v2',
        );
        $badVersionBatch = $badVersionAdapter->resolveSummaryBatch(
            refs: [EntityRef::of('aifina.invoice', $dealInvId)],
            ctx: $accountantCtx,
            activeCapabilities: ['aifina.ledger.read', 'aifina.reconciliation.read'],
        );
        self::assertArrayNotHasKey('deeplink_placement', $badVersionBatch['aifina.invoice:'.$dealInvId]['summary']);

        // 6. Ambiguous manifest (two entity.card.tab placements targeting sales.deal) emits no deeplink.
        $ambiguousManifest = (new AiFinaFederatedModule())->readManifestJson();
        $ambiguousManifest['placements'][] = [
            'placement_code' => 'aifina_deal_postings_tab_dup',
            'slot' => 'entity.card.tab',
            'i18n_title_key' => 'apps.aifina.tab.deal_postings_dup',
            'icon' => 'receipt-russian-ruble',
            'priority' => 70,
            'target_filter' => ['entity_types' => ['sales.deal']],
            'access_gate' => [
                'require_app_seat' => true,
                'required_capabilities' => ['aifina.ledger.read'],
                'min_tariff_feature' => 'accounting.aifina_federation.enabled',
            ],
            'render_mode' => 'native_packman_panel',
        ];
        $tmpPath = sys_get_temp_dir().'/aifina_c25c_'.bin2hex(random_bytes(8)).'.json';
        file_put_contents($tmpPath, json_encode($ambiguousManifest, JSON_THROW_ON_ERROR));
        try {
            $ambiguousAdapter = new AiFinaEntityAuthorityAdapter(
                links: $repo,
                federatedModule: new AiFinaFederatedModule($tmpPath),
                f1ReadOnlyProfile: false,
            );
            $ambiguousBatch = $ambiguousAdapter->resolveSummaryBatch(
                refs: [EntityRef::of('aifina.invoice', $dealInvId)],
                ctx: $accountantCtx,
                activeCapabilities: ['aifina.ledger.read', 'aifina.reconciliation.read'],
            );
            self::assertArrayNotHasKey('deeplink_placement', $ambiguousBatch['aifina.invoice:'.$dealInvId]['summary']);
        } finally {
            if (is_file($tmpPath)) {
                unlink($tmpPath);
            }
        }
    }

    private function makeLink(
        DateTimeImmutable $now,
        string $id,
        string $externalId,
        string $localEntityRef,
    ): ExternalEntityLink {
        return new ExternalEntityLink(
            id: $id,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            externalEntityType: 'aifina.invoice',
            externalEntityId: $externalId,
            externalDocNumber: '184',
            externalDocDate: '2026-12-16',
            externalStatus: 'posted',
            localEntityRef: $localEntityRef,
            linkRole: 'primary_source',
            accountingAccountCode: '62.01',
            totalNetMinor: 208333,
            totalVatMinor: 41667,
            totalGrossMinor: 250000,
            currency: 'RUB',
            lastOperationId: '01960000-0000-7000-8000-00000000dd01',
            lastSyncedAt: $now,
        );
    }

    private function makeLinksRepo(DateTimeImmutable $now): ExternalEntityLinkRepository
    {
        $links = [
            new ExternalEntityLink(
                id: '01960000-0000-7000-8000-00000000aa01',
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_A,
                externalEntityType: 'aifina.invoice',
                externalEntityId: self::INVOICE_A_ID,
                externalDocNumber: '184',
                externalDocDate: '2026-12-16',
                externalStatus: 'posted',
                localEntityRef: 'sales.deal:01960000-0000-7000-8000-000000000555',
                linkRole: 'primary_source',
                accountingAccountCode: '62.01',
                totalNetMinor: 208333,
                totalVatMinor: 41667,
                totalGrossMinor: 250000,
                currency: 'RUB',
                lastOperationId: '01960000-0000-7000-8000-00000000bb01',
                lastSyncedAt: $now,
            ),
            new ExternalEntityLink(
                id: '01960000-0000-7000-8000-00000000aa02',
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_B,
                externalEntityType: 'aifina.invoice',
                externalEntityId: self::INVOICE_B_ID,
                externalDocNumber: '184',
                externalDocDate: '2026-12-16',
                externalStatus: 'posted',
                localEntityRef: 'sales.deal:01960000-0000-7000-8000-000000000666',
                linkRole: 'primary_source',
                accountingAccountCode: '62.01',
                totalNetMinor: 100000,
                totalVatMinor: 20000,
                totalGrossMinor: 120000,
                currency: 'RUB',
                lastOperationId: '01960000-0000-7000-8000-00000000bb02',
                lastSyncedAt: $now,
            ),
            new ExternalEntityLink(
                id: '01960000-0000-7000-8000-00000000aa03',
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_A,
                externalEntityType: 'aifina.posting_journal',
                externalEntityId: self::JOURNAL_ID,
                externalDocNumber: 'J-184',
                externalDocDate: '2026-12-16',
                externalStatus: 'posted',
                localEntityRef: 'sales.deal:01960000-0000-7000-8000-000000000555',
                linkRole: 'posting_result',
                accountingAccountCode: '62.01',
                totalNetMinor: 250000,
                totalVatMinor: 0,
                totalGrossMinor: 250000,
                currency: 'RUB',
                lastOperationId: '01960000-0000-7000-8000-00000000bb03',
                lastSyncedAt: $now,
            ),
        ];

        return $this->makeLinksRepoFromList($links);
    }

    /**
     * @param list<ExternalEntityLink> $links
     */
    private function makeLinksRepoFromList(array $links): ExternalEntityLinkRepository
    {
        return new readonly class($links) implements ExternalEntityLinkRepository
        {
            /** @param list<ExternalEntityLink> $links */
            public function __construct(private array $links) {}

            public function upsert(ExternalEntityLink $link): ExternalEntityLink
            {
                return $link;
            }

            public function findByLocalEntityRef(string $accountId, string $companyId, string $localEntityRef): array
            {
                return array_values(array_filter(
                    $this->links,
                    static fn (ExternalEntityLink $l): bool => $l->accountId === $accountId
                        && $l->companyId === $companyId
                        && $l->localEntityRef === $localEntityRef,
                ));
            }

            public function findByExternalEntityRefs(string $accountId, array $visibleCompanyIds, array $externalEntityRefs): array
            {
                $out = [];
                foreach ($this->links as $link) {
                    $refKey = $link->externalEntityRef();
                    if (
                        $link->accountId === $accountId
                        && in_array($link->companyId, $visibleCompanyIds, true)
                        && in_array($refKey, $externalEntityRefs, true)
                    ) {
                        $out[$refKey] = $link;
                    }
                }

                return $out;
            }
        };
    }

    /**
     * @param list<string> $licensedSlots
     * @param list<string> $visibleCompanyIds
     */
    private function makeContext(
        string $actorId,
        array $licensedSlots,
        array $visibleCompanyIds,
        int $policyEpoch,
    ): OperationContext {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString($visibleCompanyIds[0]),
            companyMode: 'single',
            visibleCompanyIds: $visibleCompanyIds,
            actorUserId: SdkUuidV7::fromString($actorId),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.hq',
            licensedAppSlots: $licensedSlots,
            policyEpoch: $policyEpoch,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 90_000_000_000,
            channel: 'rest',
        );
    }
}
