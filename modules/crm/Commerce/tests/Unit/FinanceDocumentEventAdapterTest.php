<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice;
use FlexCrm\Modules\Commerce\Domain\Entities\QuoteLineItem;
use FlexCrm\Modules\Commerce\Domain\Events\CommercialDocumentPostedEvent;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\RationalVatRate;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\AuthoritativeInvoiceLine;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\AuthoritativeInvoiceSnapshot;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\AuthoritativeInvoiceSnapshotSource;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\CommerceDraftBasisResolver;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\CommerceFinanceDocumentBridge;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\EventResolutionResult;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\FinanceDocumentEventAdapter;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentKind;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
require_once $repoRoot.'/packages/testing/tests/bootstrap.php';
require_once $repoRoot.'/apps/crm/vendor/autoload.php';
foreach ([
    '/modules/crm/Commerce/src/Domain/ValueObjects/MoneyLineTotals.php',
    '/modules/crm/Commerce/src/Domain/ValueObjects/RationalVatRate.php',
    '/modules/crm/Commerce/src/Domain/Entities/QuoteLineItem.php',
    '/modules/crm/Commerce/src/Domain/Entities/CommercialInvoice.php',
    '/modules/crm/Commerce/src/Domain/Events/CommercialDocumentPostedEvent.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/AuthoritativeInvoiceLine.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/AuthoritativeInvoiceSnapshot.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/AuthoritativeInvoiceSnapshotSource.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/ResolvedDraftBasis.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/CommerceDraftBasisResolver.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/EventResolutionResult.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/FinanceDocumentEventAdapter.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/CommerceFinanceDocumentBridge.php',
] as $rel) {
    require_once $repoRoot.$rel;
}

final class FinanceDocumentEventAdapterTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01940000-0000-7000-8000-000000000002';
    private const string COUNTERPARTY_ID = '01940000-0000-7000-8000-000000000003';
    private const string DEAL_ID = '01940000-0000-7000-8000-000000000012';
    private const string INVOICE_X_ID = '01940000-0000-7000-8000-000000000020';
    private const string ORDER_ID = '01940000-0000-7000-8000-000000000025';
    private const string OP_ID = '01940000-0000-7000-8000-000000000030';
    private const string ACTOR_ID = '01940000-0000-7000-8000-000000000091';
    private const string ROLE_ID = '01940000-0000-7000-8000-000000000092';
    private const string ORG_ID = 'org_01J00000000000000000000001';
    private const string DIR_ID = 'dir_01J00000000000000000000006';

    public function testZ287ThreeSourcesProduceIdenticalBasisAndH4AndKeepV1Intact(): void
    {
        $source = $this->inMemorySource([
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'command'),
        ]);
        $bridge = new CommerceFinanceDocumentBridge(static function (EventEnvelope $env): void {});

        // 1. Manual command snapshot
        $manual = $bridge->resolveDraftBasis(
            source: $source,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            dealId: self::DEAL_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceInvoiceId: self::INVOICE_X_ID,
            settlementPartId: 'P3',
            requestedRevision: 4,
            operationId: self::OP_ID,
            expectedLeaderMode: 'command',
        );

        // 2. Full FinanceDocumentReadyV1 event produced by unchanged v1 bridge
        $fullEnv = $this->buildFullEventEnvelope($bridge, revision: 4);
        self::assertArrayHasKey('lines', $fullEnv->payload);
        self::assertArrayHasKey('document_jcs_sha256', $fullEnv->payload);

        $fromFull = $bridge->resolveDraftBasisFromEvent(
            envelope: $fullEnv,
            source: $source,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::ORG_ID,
            externalSystem: 'EXT_DEALS',
            settlementPartId: 'P3',
            operationId: self::OP_ID,
            expectedDealId: self::DEAL_ID,
        );

        // 3. Short CommercialDocumentPostedEvent after PDF (unchanged v1 payload: 15 fields, no lines)
        $shortEnv = $this->buildShortEventEnvelope(dealId: self::DEAL_ID, revision: 4);
        self::assertArrayNotHasKey('lines', $shortEnv->payload);
        self::assertArrayNotHasKey('document_revision', $shortEnv->payload);

        $fromShort = $bridge->resolveDraftBasisFromEvent(
            envelope: $shortEnv,
            source: $source,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::ORG_ID,
            externalSystem: 'EXT_DEALS',
            settlementPartId: 'P3',
            operationId: self::OP_ID,
            expectedDealId: self::DEAL_ID,
        );

        self::assertSame(EventResolutionResult::FORMAT_FULL_V1, $fromFull->format);
        self::assertSame(EventResolutionResult::FORMAT_SHORT_V1, $fromShort->format);

        // All three yield identical B, k4, h4
        self::assertSame($manual->basisKeySha256, $fromFull->resolvedBasis->basisKeySha256);
        self::assertSame($manual->basisKeySha256, $fromShort->resolvedBasis->basisKeySha256);
        self::assertSame($manual->attemptKey, $fromFull->resolvedBasis->attemptKey);
        self::assertSame($manual->attemptKey, $fromShort->resolvedBasis->attemptKey);
        self::assertSame($manual->bodyDigestSha256, $fromFull->resolvedBasis->bodyDigestSha256);
        self::assertSame($manual->bodyDigestSha256, $fromShort->resolvedBasis->bodyDigestSha256);

        // Command leader mode -> incoming events MUST be reconcile_only (never start attempt o4)
        self::assertSame(EventResolutionResult::ACTION_RECONCILE_ONLY, $fromFull->action);
        self::assertFalse($fromFull->shouldReserveOperation);
        self::assertSame(EventResolutionResult::ACTION_RECONCILE_ONLY, $fromShort->action);
        self::assertFalse($fromShort->shouldReserveOperation);
    }

    public function testZ288EventLeaderReplayWithNewEventIdAndMissingDelegation(): void
    {
        $delegatedSource = $this->inMemorySource([
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'event', delegationRef: 'del-evt-01'),
        ]);
        $adapter = new FinanceDocumentEventAdapter($delegatedSource);

        $ev1 = $this->buildShortEventEnvelope(dealId: self::DEAL_ID, revision: 4, eventId: UuidV7::generate());
        $res1 = $adapter->resolveFromEnvelope($ev1, self::ACCOUNT_ID, self::COMPANY_ID, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', 'P3', self::OP_ID, self::DEAL_ID);
        self::assertSame(EventResolutionResult::ACTION_START_ATTEMPT, $res1->action);
        self::assertTrue($res1->shouldReserveOperation);
        self::assertFalse($res1->replayedAttempt);

        // Replay with different eventId -> identical k4/h4, shouldReserveOperation=false
        $ev2 = $this->buildShortEventEnvelope(dealId: self::DEAL_ID, revision: 4, eventId: UuidV7::generate());
        self::assertNotSame($ev1->eventId, $ev2->eventId);
        $res2 = $adapter->resolveFromEnvelope(
            envelope: $ev2,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::ORG_ID,
            externalSystem: 'EXT_DEALS',
            settlementPartId: 'P3',
            operationId: self::OP_ID,
            expectedDealId: self::DEAL_ID,
            existingAttemptKey: $res1->resolvedBasis->attemptKey,
        );
        self::assertSame($res1->resolvedBasis->attemptKey, $res2->resolvedBasis->attemptKey);
        self::assertSame($res1->resolvedBasis->bodyDigestSha256, $res2->resolvedBasis->bodyDigestSha256);
        self::assertTrue($res2->replayedAttempt);
        self::assertFalse($res2->shouldReserveOperation);

        // Without delegation in event mode -> 403 fail closed (0 operations)
        $noDelAdapter = new FinanceDocumentEventAdapter($this->inMemorySource([
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'event', delegationRef: null),
        ]));
        try {
            $_ = $noDelAdapter->resolveFromEnvelope($ev1, self::ACCOUNT_ID, self::COMPANY_ID, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', 'P3', self::OP_ID, self::DEAL_ID);
            self::fail('Expected commerce.event_delegation_required');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.event_delegation_required', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }
    }

    public function testRejectsNullDealIdMissingRev4WhenRev5ExistsIncompletePayloadAndInvoiceIssued(): void
    {
        $bridge = new CommerceFinanceDocumentBridge(static function (EventEnvelope $env): void {});
        $rev5OnlySource = $this->inMemorySource([
            $this->makeSnapshot(revision: 5, line2Minor: 24050, leaderMode: 'command'),
        ]);
        $adapterRev5Only = new FinanceDocumentEventAdapter($rev5OnlySource);

        // Missing rev 4 when rev 5 exists -> NEVER choose rev 5
        try {
            $_ = $adapterRev5Only->resolveFromEnvelope(
                $this->buildShortEventEnvelope(dealId: self::DEAL_ID, revision: 4),
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                'inst-cloud-01',
                'cloud',
                self::ORG_ID,
                'EXT_DEALS',
                'P3',
                self::OP_ID,
            );
            self::fail('Expected commerce.snapshot_revision_missing');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.snapshot_revision_missing', $e->errorCode);
            self::assertSame(422, $e->httpStatus());
            self::assertSame([5], $e->context['available_revisions'] ?? null);
        }

        // dealId = null in short event -> 422
        $rev4Adapter = new FinanceDocumentEventAdapter($this->inMemorySource([
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'command'),
        ]));
        try {
            $_ = $rev4Adapter->resolveFromEnvelope(
                $this->buildShortEventEnvelope(dealId: null, revision: 4),
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                'inst-cloud-01',
                'cloud',
                self::ORG_ID,
                'EXT_DEALS',
                'P3',
                self::OP_ID,
            );
            self::fail('Expected commerce.event_deal_missing');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.event_deal_missing', $e->errorCode);
            self::assertSame(422, $e->httpStatus());
        }

        // commerce.invoice.issued.v1 -> rejected
        try {
            $_ = $rev4Adapter->resolveFromEnvelope(
                $this->buildShortEventEnvelope(dealId: self::DEAL_ID, revision: 4, eventType: 'commerce.invoice.issued.v1'),
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                'inst-cloud-01',
                'cloud',
                self::ORG_ID,
                'EXT_DEALS',
                'P3',
                self::OP_ID,
            );
            self::fail('Expected commerce.unsupported_event_type');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.unsupported_event_type', $e->errorCode);
        }

        // Untrusted producer -> 403
        try {
            $_ = $rev4Adapter->resolveFromEnvelope(
                $this->buildShortEventEnvelope(dealId: self::DEAL_ID, revision: 4, producerCell: 'external'),
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                'inst-cloud-01',
                'cloud',
                self::ORG_ID,
                'EXT_DEALS',
                'P3',
                self::OP_ID,
            );
            self::fail('Expected commerce.untrusted_event_producer');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.untrusted_event_producer', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        // Incomplete payload -> 422
        $incompleteEnv = $this->wrapEnvelope(['document_kind' => 'invoice'], 4);
        try {
            $_ = $rev4Adapter->resolveFromEnvelope($incompleteEnv, self::ACCOUNT_ID, self::COMPANY_ID, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', 'P3', self::OP_ID);
            self::fail('Expected commerce.unknown_finance_event_format');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.unknown_finance_event_format', $e->errorCode);
        }

        // Tampered totals in short event vs authoritative snapshot -> 409
        $tamperedShort = $this->buildShortEventEnvelope(dealId: self::DEAL_ID, revision: 4, totalGrossMinor: 33550, totalNetMinor: 33550);
        try {
            $_ = $rev4Adapter->resolveFromEnvelope($tamperedShort, self::ACCOUNT_ID, self::COMPANY_ID, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', 'P3', self::OP_ID);
            self::fail('Expected commerce.event_snapshot_mismatch');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.event_snapshot_mismatch', $e->errorCode);
            self::assertSame(409, $e->httpStatus());
        }

        // Tampered digest in full event -> 422
        $fullEnv = $this->buildFullEventEnvelope($bridge, revision: 4);
        $tamperedPayload = $fullEnv->payload;
        $tamperedPayload['document_jcs_sha256'] = str_repeat('0', 64);
        try {
            $_ = $rev4Adapter->resolveFromEnvelope($this->wrapEnvelope($tamperedPayload, 4), self::ACCOUNT_ID, self::COMPANY_ID, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', 'P3', self::OP_ID);
            self::fail('Expected commerce.event_digest_mismatch');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.event_digest_mismatch', $e->errorCode);
        }
    }

    private function buildFullEventEnvelope(CommerceFinanceDocumentBridge $bridge, int $revision): EventEnvelope
    {
        $vat0 = new RationalVatRate(0, 1, 'vat_0', false);
        $line1 = new QuoteLineItem(UuidV7::generate(), self::COMPANY_ID, self::DEAL_ID, 1, 'SKU-A', 'Line 1', 'SKU-A', '1.000000', 10000, $vat0, new MoneyLineTotals(10000, 0, 10000, 'RUB'));
        $line2 = new QuoteLineItem(UuidV7::generate(), self::COMPANY_ID, self::DEAL_ID, 2, 'SKU-B', 'Line 2', 'SKU-B', '1.000000', 24050, $vat0, new MoneyLineTotals(24050, 0, 24050, 'RUB'));
        $invoice = new CommercialInvoice(self::INVOICE_X_ID, self::COMPANY_ID, self::ORDER_ID, 'INV-X', 'draft', '2026-12-20', 'RUB', new MoneyLineTotals(34050, 0, 34050, 'RUB'));

        $doc = $bridge->mapInvoiceToFinanceDocument(
            accountId: self::ACCOUNT_ID,
            invoice: $invoice,
            items: [$line1, $line2],
            counterpartyCompanyId: self::COUNTERPARTY_ID,
            counterpartyInn: '7707083893',
            counterpartyKpp: '770801001',
            operationId: self::OP_ID,
            documentRevision: $revision,
            documentKind: FinanceDocumentKind::CommercialInvoice,
            relatedEntityRefs: [EntityRef::of('sales.deal', self::DEAL_ID)],
        );

        return $bridge->publishDocumentReady($doc, new DateTimeImmutable('2026-12-20T10:00:00Z'), self::ACTOR_ID, self::ROLE_ID);
    }

    private function buildShortEventEnvelope(
        ?string $dealId,
        int $revision,
        string $eventType = CommercialDocumentPostedEvent::EVENT_TYPE,
        string $producerCell = 'crm',
        ?string $eventId = null,
        int $totalNetMinor = 34050,
        int $totalGrossMinor = 34050,
    ): EventEnvelope {
        $ev = new CommercialDocumentPostedEvent(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            documentKind: 'invoice',
            documentId: self::INVOICE_X_ID,
            documentNumber: 'INV-X',
            orderId: self::ORDER_ID,
            quoteId: null,
            dealId: $dealId,
            shipmentTaxDate: '2026-12-20',
            totalNetMinor: $totalNetMinor,
            totalVatMinor: 0,
            totalGrossMinor: $totalGrossMinor,
            currency: 'RUB',
            eventId: $eventId ?? UuidV7::generate(),
            occurredAt: new DateTimeImmutable('2026-12-20T10:00:00Z'),
        );

        return $this->wrapEnvelope($ev->payload(), $revision, $eventType, $producerCell, $ev->eventId());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function wrapEnvelope(
        array $payload,
        int $revision,
        string $eventType = CommercialDocumentPostedEvent::EVENT_TYPE,
        string $producerCell = 'crm',
        ?string $eventId = null,
    ): EventEnvelope {
        $jcs = (new JcsCanonicalizer())->canonicalizeValue($payload, true);

        return new EventEnvelope(
            eventId: $eventId ?? UuidV7::generate(),
            eventType: $eventType,
            schemaVersion: 1,
            occurredAt: new DateTimeImmutable('2026-12-20T10:00:00Z'),
            producerCell: $producerCell,
            routingScope: 'intra_account',
            accountId: self::ACCOUNT_ID,
            scopeId: self::COMPANY_ID,
            originScopeType: 'company',
            originScopeId: self::COMPANY_ID,
            actorType: 'human',
            actorId: self::ACTOR_ID,
            activeRoleId: self::ROLE_ID,
            orderingKey: 'commerce:document:'.self::INVOICE_X_ID,
            orderingSeq: $revision,
            revision: $revision,
            payloadSha256: JcsDigest::ofCanonical($jcs)->value,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            causationId: self::OP_ID,
            correlationId: self::OP_ID,
            payload: $payload,
        );
    }

    private function makeSnapshot(int $revision, int $line2Minor, ?string $leaderMode, ?string $delegationRef = null): AuthoritativeInvoiceSnapshot
    {
        $total = 10000 + $line2Minor;

        return new AuthoritativeInvoiceSnapshot(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            dealId: self::DEAL_ID,
            sourceInvoiceId: self::INVOICE_X_ID,
            sourceNumber: 'INV-X',
            settlementPartId: 'P3',
            snapshotRevision: $revision,
            economicDate: '2026-12-20',
            directionId: self::DIR_ID,
            accountingDirection: 'receivable_sale',
            counterpartyEntityRef: 'sales.company:'.self::COUNTERPARTY_ID,
            counterpartyInn: '7707083893',
            counterpartyKpp: '770801001',
            currency: 'RUB',
            totalNetMinor: $total,
            totalVatMinor: 0,
            totalGrossMinor: $total,
            lines: [
                new AuthoritativeInvoiceLine(1, 'SKU-A', 'Line 1', '796', '1.000000', 10000, 0, 1, 'vat_0', 'HALF_UP', 10000, 0, 10000, 'RUB'),
                new AuthoritativeInvoiceLine(2, 'SKU-B', 'Line 2', '796', '1.000000', $line2Minor, 0, 1, 'vat_0', 'HALF_UP', $line2Minor, 0, $line2Minor, 'RUB'),
            ],
            leaderMode: $leaderMode,
            delegationRef: $delegationRef,
        );
    }

    /**
     * @param list<AuthoritativeInvoiceSnapshot> $snapshots
     */
    private function inMemorySource(array $snapshots): AuthoritativeInvoiceSnapshotSource
    {
        return new class($snapshots) implements AuthoritativeInvoiceSnapshotSource {
            /** @param list<AuthoritativeInvoiceSnapshot> $snapshots */
            public function __construct(private array $snapshots) {}

            public function findExactRevision(string $accountId, string $companyId, string $sourceInvoiceId, string $settlementPartId, int $revision): ?AuthoritativeInvoiceSnapshot
            {
                foreach ($this->snapshots as $s) {
                    if (
                        $s->accountId === $accountId
                        && $s->companyId === $companyId
                        && $s->sourceInvoiceId === $sourceInvoiceId
                        && $s->settlementPartId === $settlementPartId
                        && $s->snapshotRevision === $revision
                    ) {
                        return $s;
                    }
                }

                return null;
            }

            public function listAvailableRevisions(string $accountId, string $companyId, string $sourceInvoiceId, string $settlementPartId): array
            {
                $revs = [];
                foreach ($this->snapshots as $s) {
                    if (
                        $s->accountId === $accountId
                        && $s->companyId === $companyId
                        && $s->sourceInvoiceId === $sourceInvoiceId
                        && $s->settlementPartId === $settlementPartId
                    ) {
                        $revs[] = $s->snapshotRevision;
                    }
                }
                sort($revs);

                return $revs;
            }
        };
    }
}
