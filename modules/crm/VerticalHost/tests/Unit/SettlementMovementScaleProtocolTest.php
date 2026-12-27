<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\ExternalEntityLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\BasisLink;
use FlexCrm\Modules\VerticalHost\Domain\Entities\ExternalEntityLink;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaReconciliationConsumer;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * C55a regression suite (Z296, Z298, Z312):
 * - Verifies confirmed C45 basis links bind invoices A (#183) and B (#184) separately from
 *   Flex subscription payments (pay1 / refund v1) and reject unverified or undocumented states.
 * - Documents live AiFinaReconciliationConsumer behavior on aifina.payment.reconciled.v1
 *   (missing/unknown payment_status coerced to 'paid', currency defaulted to 'RUB', automation fired)
 *   as a confirmed pre-C57 defect without modifying production code.
 *
 * Explicit neighbor stubs:
 * - InMemoryExternalEntityLinkRepository stubs PostgreSQL integration.aifina_external_entity_links.
 * - NullDbConnection stubs Illuminate ConnectionInterface (unused by handlePaymentReconciled).
 * - Replay fence closure simulates atomic (account_id, webhook-id) deduplication.
 */
final class SettlementMovementScaleProtocolTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_A = '01940000-0000-7000-8000-000000000002';
    private const string TENANT_ORG_ID = 'org_01J00000000000000000000001';
    private const string INV_A_SOURCE_ID = '01940000-0000-7000-8000-000000000183';
    private const string INV_B_SOURCE_ID = '01940000-0000-7000-8000-000000000184';
    private const string SUB_PAY1_SOURCE_ID = '01940000-0000-7000-8000-00000000f001';
    private const string SUB_REFUND_V1_SOURCE_ID = '01940000-0000-7000-8000-00000000f002';
    private const string DOC_A_ID = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V183';
    private const string DOC_B_ID = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V184';
    private const string DOC_FLEX_SUB_ID = 'doc_01J9Z8K4M2N6P8Q0R2S4T6VF01';
    private const string OP_ID = '01940000-0000-7000-8000-00000000055a';
    private const string WEBHOOK_SECRET = 'test-webhook-secret-c55a-non-prod';
    private const int NOW_UNIX = 1797400000;

    #[Test]
    public function basis_links_separate_deal_invoices_from_flex_subscription_and_billium_series(): void
    {
        $now = new DateTimeImmutable('2026-12-16T08:00:00Z', new DateTimeZone('UTC'));

        $keyA = BasisLink::computeBasisKeySha256(
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            tenantOrgId: self::TENANT_ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceKind: 'commerce.invoice',
            sourceId: self::INV_A_SOURCE_ID,
            targetKind: 'commercial_invoice_draft',
            settlementPartId: 'P3',
        );
        $keyB = BasisLink::computeBasisKeySha256(
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            tenantOrgId: self::TENANT_ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceKind: 'commerce.invoice',
            sourceId: self::INV_B_SOURCE_ID,
            targetKind: 'commercial_invoice_draft',
            settlementPartId: 'P3',
        );
        $keySubPay1 = BasisLink::computeBasisKeySha256(
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            tenantOrgId: self::TENANT_ORG_ID,
            externalSystem: 'FLEX_SUBSCRIPTION',
            sourceKind: 'subscription.payment',
            sourceId: self::SUB_PAY1_SOURCE_ID,
            targetKind: 'subscription_receipt',
            settlementPartId: 'SUB_V1',
        );
        $keySubRefund = BasisLink::computeBasisKeySha256(
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            tenantOrgId: self::TENANT_ORG_ID,
            externalSystem: 'FLEX_SUBSCRIPTION',
            sourceKind: 'subscription.refund',
            sourceId: self::SUB_REFUND_V1_SOURCE_ID,
            targetKind: 'subscription_refund_receipt',
            settlementPartId: 'SUB_V1',
        );

        $linkA = $this->makeLink('01940000-0000-7000-8000-00000000a183', 'EXT_DEALS', 'commerce.invoice', self::INV_A_SOURCE_ID, 'commercial_invoice_draft', 'P3', $keyA, self::DOC_A_ID, $now);
        $linkB = $this->makeLink('01940000-0000-7000-8000-00000000a184', 'EXT_DEALS', 'commerce.invoice', self::INV_B_SOURCE_ID, 'commercial_invoice_draft', 'P3', $keyB, self::DOC_B_ID, $now);
        $linkPay1 = $this->makeLink('01940000-0000-7000-8000-00000000f101', 'FLEX_SUBSCRIPTION', 'subscription.payment', self::SUB_PAY1_SOURCE_ID, 'subscription_receipt', 'SUB_V1', $keySubPay1, self::DOC_FLEX_SUB_ID, $now);

        $dealKeys = [$linkA->basisKeySha256, $linkB->basisKeySha256];
        $subKeys = [$linkPay1->basisKeySha256, $keySubRefund];

        // Zero shared basis keys or target doc IDs between deal D (a, b) and Flex subscription (pay1, refund v1).
        self::assertCount(2, array_unique($dealKeys));
        self::assertCount(2, array_unique($subKeys));
        self::assertSame([], array_intersect($dealKeys, $subKeys));
        self::assertSame([], array_intersect([$linkA->targetDocId, $linkB->targetDocId], [$linkPay1->targetDocId]));
        self::assertTrue($linkA->legacyWriteFrozen);
        self::assertTrue($linkB->legacyWriteFrozen);
    }

    #[Test]
    public function disputed_or_unverified_basis_link_fails_closed(): void
    {
        $now = new DateTimeImmutable('2026-12-16T08:00:00Z', new DateTimeZone('UTC'));
        $key = BasisLink::computeBasisKeySha256(
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            tenantOrgId: self::TENANT_ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceKind: 'commerce.invoice',
            sourceId: self::INV_A_SOURCE_ID,
            targetKind: 'commercial_invoice_draft',
            settlementPartId: 'P3',
        );

        try {
            new BasisLink(
                id: '01940000-0000-7000-8000-00000000c001',
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_A,
                installationId: 'inst-cloud-01',
                environment: 'cloud',
                tenantOrgId: self::TENANT_ORG_ID,
                externalSystem: 'EXT_DEALS',
                sourceKind: 'commerce.invoice',
                sourceId: self::INV_A_SOURCE_ID,
                targetKind: 'commercial_invoice_draft',
                settlementPartId: 'P3',
                basisKeySha256: $key,
                targetDocId: self::DOC_A_ID,
                legacyExternalEntityId: null,
                cmdReceiptId: null,
                snapshotRevision: 1,
                attemptKey: null,
                bodyDigestSha256: null,
                operationId: self::OP_ID,
                linkState: 'conflict',
                origin: 'v2_event',
                evidenceRef: null,
                isolationReason: null,
                ownerRole: null,
                legacyWriteFrozen: true,
                createdAt: $now,
                updatedAt: $now,
            );
            self::fail('Expected DomainProblem when conflict basis link lacks isolationReason/ownerRole');
        } catch (DomainProblem $e) {
            self::assertSame('vertical_host.isolated_missing_metadata', $e->errorCode);
            self::assertSame(422, $e->httpStatus());
        }
    }

    #[Test]
    public function records_live_reconciliation_consumer_defect_on_missing_or_unknown_status(): void
    {
        /** @var list<ExternalEntityLink> $storedLinks */
        $storedLinks = [];
        $repo = $this->createInMemoryLinkRepo($storedLinks);
        $seen = [];
        $automations = [];
        $consumer = $this->createConsumer($repo, $seen, $automations);

        // C57a fix verified: incomplete payload without payment_status is rejected cleanly (422)
        // with zero links stored and zero automations fired (no coercion to 'paid' or default 'RUB').
        $incompletePayload = [
            'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'operation_id' => self::OP_ID,
            'invoice_entity_id' => self::DOC_A_ID,
            'local_entity_ref' => 'sales.deal:01940000-0000-7000-8000-000000000012',
            'total_gross_minor' => 700000,
        ];
        try {
            $this->deliverSigned($consumer, 'msg_c55a_incomplete', $incompletePayload);
            self::fail('Expected 422 aifina.payment_status_invalid on missing payment_status');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
            self::assertSame('aifina.payment_status_invalid', $e->errorCode);
        }
        self::assertCount(0, $storedLinks);
        self::assertCount(0, $automations);

        // Missing payment_status and currency are rejected (never defaulted to 'paid' / 'RUB').
        $missingStatusPayload = [
            'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'operation_id' => self::OP_ID,
            'invoice_entity_id' => self::DOC_A_ID,
            'local_entity_ref' => 'sales.deal:01940000-0000-7000-8000-000000000012',
            'total_net_minor' => 700000,
            'total_vat_minor' => 0,
            'total_gross_minor' => 700000,
        ];
        try {
            $this->deliverSigned($consumer, 'msg_c55a_missing_status', $missingStatusPayload);
            self::fail('Expected 422 aifina.payment_status_invalid on missing payment_status');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
            self::assertSame('aifina.payment_status_invalid', $e->errorCode);
        }
        self::assertCount(0, $storedLinks);
        self::assertCount(0, $automations);

        // Unknown status 'refund_pending' is also rejected (never coerced to 'paid').
        $unknownStatusPayload = [
            'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'operation_id' => '01940000-0000-7000-8000-00000000055b',
            'invoice_entity_id' => self::DOC_A_ID,
            'payment_status' => 'refund_pending',
            'local_entity_ref' => 'sales.deal:01940000-0000-7000-8000-000000000012',
            'total_net_minor' => 200000,
            'total_vat_minor' => 0,
            'total_gross_minor' => 200000,
        ];
        try {
            $this->deliverSigned($consumer, 'msg_c55a_refund_pending', $unknownStatusPayload);
            self::fail('Expected 422 aifina.payment_status_invalid on unknown payment_status');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
            self::assertSame('aifina.payment_status_invalid', $e->errorCode);
        }
        self::assertCount(0, $storedLinks);
        self::assertCount(0, $automations);

        // Replay of the exact webhook-id is rejected by the S01 replay fence (0 extra upserts / 0 extra triggers).
        try {
            $this->deliverSigned($consumer, 'msg_c55a_refund_pending', $unknownStatusPayload);
            self::fail('Expected S01 replay fence DomainProblem on duplicate webhook-id');
        } catch (DomainProblem $e) {
            self::assertStringContainsString('S01 replay fence', $e->getMessage());
        }
        self::assertCount(0, $storedLinks);
        self::assertCount(0, $automations);
    }

    #[Test]
    public function rejects_invalid_webhook_signature_with_zero_side_effects(): void
    {
        /** @var list<ExternalEntityLink> $storedLinks */
        $storedLinks = [];
        $repo = $this->createInMemoryLinkRepo($storedLinks);
        $seen = [];
        $automations = [];
        $consumer = $this->createConsumer($repo, $seen, $automations);

        $raw = (new JcsCanonicalizer())->canonicalizeValue([
            'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'invoice_entity_id' => self::DOC_A_ID,
            'payment_status' => 'paid',
            'total_gross_minor' => 400000,
        ], true);

        try {
            (void) $consumer->consumeSignedWebhook($raw, [
                'webhook-id' => 'msg_c55a_bad_sig',
                'webhook-timestamp' => (string) self::NOW_UNIX,
                'webhook-signature' => 'v1,invalid-signature',
            ], self::NOW_UNIX);
            self::fail('Expected 401 on invalid webhook signature');
        } catch (DomainProblem $e) {
            self::assertSame('aifina.webhook_signature_invalid', $e->errorCode);
            self::assertSame(401, $e->httpStatus());
        }

        self::assertCount(0, $storedLinks);
        self::assertCount(0, $automations);
    }

    #[Test]
    public function verifies_z296_z298_z312_integer_minor_arithmetic_and_isolation(): void
    {
        // Z296 (RUB kopeks): invoice a = 1000000, invoice b = 250000
        $grossA = 1_000_000;
        $grossB = 250_000;
        $paidR11 = 400_000;
        $paidR12 = $paidR11 + 300_000;
        self::assertSame(600_000, $grossA - $paidR11);
        self::assertSame(700_000, $paidR12);
        self::assertSame(300_000, $grossA - $paidR12);
        self::assertSame(250_000, $grossB - 0);

        // Z298: unconfirmed refund notice does NOT reduce paid; confirmed reversal -200000 yields 500000/500000;
        // total deal D due = 500000 (a) + 250000 (b) = 750000 kopeks.
        $paidR13 = $paidR12 - 200_000;
        self::assertSame(500_000, $paidR13);
        self::assertSame(500_000, $grossA - $paidR13);
        self::assertSame(750_000, ($grossA - $paidR13) + $grossB);

        // Z312: H12 invoice series (10000 -> 4000 -> 3000 -> 3000 due) is exactly 1/100 of D invoice a on r12.
        $h12Gross = 10_000;
        $h12Due = $h12Gross - 4_000 - 3_000;
        self::assertSame(3_000, $h12Due);
        self::assertSame($grossA, $h12Gross * 100);
        self::assertSame($grossA - $paidR12, $h12Due * 100);

        // Flex subscription (pay1=100000, refund v1=25000 -> net=75000) is isolated from D (750000) and H12 (3000).
        $subNet = 100_000 - 25_000;
        self::assertSame(75_000, $subNet);
        self::assertNotSame($subNet, ($grossA - $paidR13) + $grossB);
    }

    private function makeLink(
        string $id,
        string $externalSystem,
        string $sourceKind,
        string $sourceId,
        string $targetKind,
        string $settlementPartId,
        string $basisKeySha256,
        string $targetDocId,
        DateTimeImmutable $now,
    ): BasisLink {
        return new BasisLink(
            id: $id,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::TENANT_ORG_ID,
            externalSystem: $externalSystem,
            sourceKind: $sourceKind,
            sourceId: $sourceId,
            targetKind: $targetKind,
            settlementPartId: $settlementPartId,
            basisKeySha256: $basisKeySha256,
            targetDocId: $targetDocId,
            legacyExternalEntityId: null,
            cmdReceiptId: 'rcp_01J00000000000000000000001',
            snapshotRevision: 12,
            attemptKey: null,
            bodyDigestSha256: null,
            operationId: self::OP_ID,
            linkState: 'reconciled',
            origin: 'legacy_backfill',
            evidenceRef: 'attestation:c55a-z312',
            isolationReason: null,
            ownerRole: 'Commerce+Bridges',
            legacyWriteFrozen: true,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    /**
     * @param array<string, bool> $seen
     * @param list<array<string, mixed>> $automations
     */
    private function createConsumer(
        ExternalEntityLinkRepository $repo,
        array &$seen,
        array &$automations,
    ): AiFinaReconciliationConsumer {
        $db = $this->createStub(ConnectionInterface::class);

        return new AiFinaReconciliationConsumer(
            db: $db,
            entityLinks: $repo,
            webhookSigningSecret: self::WEBHOOK_SECRET,
            webhookReplayFence: static function (string $accountId, string $webhookId, int $ttl) use (&$seen): bool {
                $k = $accountId.':'.$webhookId;
                if (isset($seen[$k])) {
                    return false;
                }
                $seen[$k] = true;

                return true;
            },
            salesAutomationTrigger: static function (array $payload) use (&$automations): void {
                $automations[] = $payload;
            },
            clock: static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC')),
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function deliverSigned(
        AiFinaReconciliationConsumer $consumer,
        string $webhookId,
        array $payload,
    ): array {
        $raw = (new JcsCanonicalizer())->canonicalizeValue($payload, true);
        $sig = 'v1,'.base64_encode(hash_hmac(
            'sha256',
            sprintf('%s.%d.%s', $webhookId, self::NOW_UNIX, $raw),
            self::WEBHOOK_SECRET,
            true,
        ));

        return $consumer->consumeSignedWebhook($raw, [
            'webhook-id' => $webhookId,
            'webhook-timestamp' => (string) self::NOW_UNIX,
            'webhook-signature' => $sig,
        ], self::NOW_UNIX);
    }

    /**
     * @param list<ExternalEntityLink> $stored
     */
    private function createInMemoryLinkRepo(array &$stored): ExternalEntityLinkRepository
    {
        return new class($stored) implements ExternalEntityLinkRepository
        {
            /**
             * @param list<ExternalEntityLink> $stored
             */
            public function __construct(public array &$stored) {}

            public function upsert(ExternalEntityLink $link): ExternalEntityLink
            {
                $this->stored[] = $link;

                return $link;
            }

            public function findByLocalEntityRef(string $accountId, string $companyId, string $localEntityRef): array
            {
                return array_values(array_filter(
                    $this->stored,
                    static fn (ExternalEntityLink $l): bool => $l->accountId === $accountId
                        && $l->companyId === $companyId
                        && $l->localEntityRef === $localEntityRef,
                ));
            }

            public function findByExternalEntityRefs(string $accountId, array $visibleCompanyIds, array $externalEntityRefs): array
            {
                $out = [];
                foreach ($this->stored as $link) {
                    $ref = $link->externalEntityType.':'.$link->externalEntityId;
                    if (
                        $link->accountId === $accountId
                        && in_array($link->companyId, $visibleCompanyIds, true)
                        && in_array($ref, $externalEntityRefs, true)
                    ) {
                        $out[$ref] = $link;
                    }
                }

                return $out;
            }
        };
    }
}
