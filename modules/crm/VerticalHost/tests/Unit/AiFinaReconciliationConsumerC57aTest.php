<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\ExternalEntityLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\ExternalEntityLink;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaReconciliationConsumer;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C57a unit/regression suite (`Z297`, `Z300`).
 *
 * Explicit neighbor stubs:
 * - In-memory ExternalEntityLinkRepository stub replaces PostgreSQL link table.
 * - Stub ConnectionInterface (unused by payment/signal paths).
 * - Closure replay fence simulates atomic `(account_id, webhook-id)` deduplication.
 * - Closure reconciliationRefreshRequester records read-refresh invocations without live Aifina HTTP.
 */
final class AiFinaReconciliationConsumerC57aTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_A = '01940000-0000-7000-8000-000000000002';
    private const string COMPANY_B = '01940000-0000-7000-8000-000000000099';
    private const string DOC_A_ID = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V183';
    private const string OP_ID = '01940000-0000-7000-8000-00000000057a';
    private const string SECRET = 'test-c57a-webhook-secret-non-prod';
    private const int NOW_UNIX = 1797400000;

    #[Test]
    public function f3_pilot_profile_blocks_upsert_and_automation_even_on_paid_and_requests_refresh_only(): void
    {
        $links = [];
        $automations = [];
        $refreshes = [];
        $seen = [];
        $consumer = $this->makeConsumer(
            links: $links,
            automations: $automations,
            refreshes: $refreshes,
            seen: $seen,
            f3PilotProfile: true,
            expectedPublisher: 'aifina-cloud',
        );

        // 1. Z300: Full paid event via signed webhook -> ZERO upsert, ZERO payment_received, ONLY refresh request
        $paidRes = $this->deliverSigned($consumer, 'wh_c57a_paid_1', [
            'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
            'publisher' => 'aifina-cloud',
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'operation_id' => self::OP_ID,
            'invoice_entity_id' => self::DOC_A_ID,
            'payment_status' => 'paid',
            'local_entity_ref' => 'sales.deal:01940000-0000-7000-8000-000000000012',
            'doc_number' => '183',
            'doc_date' => '2026-12-16',
            'total_net_minor' => 700000,
            'total_vat_minor' => 0,
            'total_gross_minor' => 700000,
            'currency' => 'RUB',
        ]);
        self::assertSame('refresh_requested', $paidRes['status']);
        self::assertFalse($paidRes['link_upserted']);
        self::assertFalse($paidRes['automation_triggered']);
        self::assertTrue($paidRes['reconciliation_requested']);
        self::assertSame(0, $paidRes['effects_count']);
        self::assertNull($paidRes['external_status']);
        self::assertSame('settlement.snapshot.v2', $paidRes['rollback_supported_to']);

        // 2. Z300: Direct consumeVerifiedPayload with PARTIAL and unknown status -> ZERO effects, never coerced to paid
        $partialRes = $consumer->consumeVerifiedPayload([
            'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
            'publisher' => 'aifina-cloud',
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'payment_status' => 'PARTIAL',
            'invoice_entity_id' => self::DOC_A_ID,
        ]);
        self::assertFalse($partialRes['link_upserted']);
        self::assertFalse($partialRes['automation_triggered']);
        self::assertFalse($partialRes['status_coerced_to_paid']);
        self::assertTrue($partialRes['status_unverified']);
        self::assertTrue($partialRes['incomplete_signal']);

        $unknownRes = $consumer->consumeVerifiedPayload([
            'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
            'publisher' => 'aifina-cloud',
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'payment_status' => 'refund_pending',
        ]);
        self::assertFalse($unknownRes['link_upserted']);
        self::assertFalse($unknownRes['automation_triggered']);
        self::assertFalse($unknownRes['status_coerced_to_paid']);
        self::assertNull($unknownRes['external_status']);

        // 3. Z297: payment-settled without invoiceId and currency + invoice-created without currency
        $settledRes = $this->deliverSigned($consumer, 'wh_c57a_settled_1', [
            'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_SETTLED_SIGNAL,
            'publisher' => 'aifina-cloud',
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'paidMinor' => 700000,
        ]);
        self::assertSame('refresh_requested', $settledRes['status']);
        self::assertTrue($settledRes['incomplete_signal']);
        self::assertFalse($settledRes['link_upserted']);
        self::assertFalse($settledRes['automation_triggered']);

        $invCreatedRes = $this->deliverSigned($consumer, 'wh_c57a_inv_created_1', [
            'event_type' => AiFinaReconciliationConsumer::EVENT_INVOICE_CREATED_SIGNAL,
            'publisher' => 'aifina-cloud',
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
        ]);
        self::assertSame('refresh_requested', $invCreatedRes['status']);
        self::assertTrue($invCreatedRes['incomplete_signal']);

        // 4. Z300: Foreign company and unknown publisher -> isolated, zero refresh, zero writes
        $foreignRes = $consumer->consumeVerifiedPayload([
            'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
            'publisher' => 'aifina-cloud',
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_B,
            'payment_status' => 'paid',
        ]);
        self::assertSame('isolated', $foreignRes['status']);
        self::assertSame('foreign_or_unknown_scope', $foreignRes['reason']);
        self::assertFalse($foreignRes['reconciliation_requested']);

        $badPubRes = $consumer->consumeVerifiedPayload([
            'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
            'publisher' => 'evil-publisher',
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'payment_status' => 'paid',
        ]);
        self::assertSame('isolated', $badPubRes['status']);
        self::assertSame('unknown_publisher', $badPubRes['reason']);
        self::assertFalse($badPubRes['reconciliation_requested']);

        self::assertCount(0, $links);
        self::assertCount(0, $automations);
        self::assertCount(5, $refreshes);
    }

    #[Test]
    public function crash_after_webhook_claim_then_retry_with_new_id_and_missing_status_causes_zero_effects(): void
    {
        $links = [];
        $automations = [];
        $refreshes = [];
        $seen = [];
        $shouldFail = true;

        $consumer = $this->makeConsumer(
            links: $links,
            automations: $automations,
            refreshes: $refreshes,
            seen: $seen,
            f3PilotProfile: true,
            onRefresh: static function () use (&$shouldFail): void {
                if ($shouldFail) {
                    throw new RuntimeException('simulated crash after replay fence claim');
                }
            },
        );

        // First delivery claims wh_c57a_crash_1 then crashes -> zero side effects
        $payload = [
            'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'local_entity_ref' => 'sales.deal:01940000-0000-7000-8000-000000000012',
        ];
        try {
            $_ = $this->deliverSigned($consumer, 'wh_c57a_crash_1', $payload);
            self::fail('Expected simulated crash after webhook replay claim');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('simulated crash', $e->getMessage());
        }
        self::assertCount(0, $links);
        self::assertCount(0, $automations);

        // Replay with same ID -> 409 S01 replay fence
        try {
            $_ = $this->deliverSigned($consumer, 'wh_c57a_crash_1', $payload);
            self::fail('Expected 409 replay fence');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.webhook_replayed', $e->errorCode);
        }

        // Retry with NEW webhook ID and missing payment_status -> zero paid coercion, zero upsert, zero trigger
        $shouldFail = false;
        $retryRes = $this->deliverSigned($consumer, 'wh_c57a_crash_2', $payload);
        self::assertSame('refresh_requested', $retryRes['status']);
        self::assertTrue($retryRes['status_unverified']);
        self::assertFalse($retryRes['status_coerced_to_paid']);
        self::assertFalse($retryRes['link_upserted']);
        self::assertFalse($retryRes['automation_triggered']);
        self::assertCount(0, $links);
        self::assertCount(0, $automations);
        self::assertCount(1, $refreshes);
    }

    #[Test]
    public function legacy_subscription_outside_f3_rejects_missing_or_unknown_status_and_incomplete_payload(): void
    {
        $links = [];
        $automations = [];
        $refreshes = [];
        $seen = [];
        $legacyConsumer = $this->makeConsumer(
            links: $links,
            automations: $automations,
            refreshes: $refreshes,
            seen: $seen,
            f3PilotProfile: false,
        );

        // Missing payment_status -> 422, zero upsert, zero automation
        try {
            $_ = $this->deliverSigned($legacyConsumer, 'wh_legacy_missing_status', [
                'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
                'account_id' => self::ACCOUNT_ID,
                'company_id' => self::COMPANY_A,
                'operation_id' => self::OP_ID,
                'invoice_entity_id' => self::DOC_A_ID,
                'local_entity_ref' => 'sales.deal:01940000-0000-7000-8000-000000000012',
                'doc_number' => '183',
                'doc_date' => '2026-12-16',
                'total_net_minor' => 700000,
                'total_vat_minor' => 0,
                'total_gross_minor' => 700000,
                'currency' => 'RUB',
            ]);
            self::fail('Expected 422 on missing payment_status');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
            self::assertSame('aifina.payment_status_invalid', $e->errorCode);
        }

        // Unknown payment_status -> 422, zero upsert, zero automation
        try {
            $_ = $this->deliverSigned($legacyConsumer, 'wh_legacy_unknown_status', [
                'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
                'account_id' => self::ACCOUNT_ID,
                'company_id' => self::COMPANY_A,
                'operation_id' => self::OP_ID,
                'invoice_entity_id' => self::DOC_A_ID,
                'payment_status' => 'refund_pending',
                'local_entity_ref' => 'sales.deal:01940000-0000-7000-8000-000000000012',
                'doc_number' => '183',
                'doc_date' => '2026-12-16',
                'total_net_minor' => 700000,
                'total_vat_minor' => 0,
                'total_gross_minor' => 700000,
                'currency' => 'RUB',
            ]);
            self::fail('Expected 422 on unknown payment_status');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
            self::assertSame('aifina.payment_status_invalid', $e->errorCode);
        }

        // Missing currency/doc_number/amounts -> 422, zero defaults
        try {
            $_ = $this->deliverSigned($legacyConsumer, 'wh_legacy_incomplete', [
                'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
                'account_id' => self::ACCOUNT_ID,
                'company_id' => self::COMPANY_A,
                'payment_status' => 'paid',
                'invoice_entity_id' => self::DOC_A_ID,
            ]);
            self::fail('Expected 422 on incomplete legacy payload');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
            self::assertSame('aifina.payment_payload_incomplete', $e->errorCode);
        }

        self::assertCount(0, $links);
        self::assertCount(0, $automations);

        // Explicit valid legacy v1 payload still works outside F3 profile
        $validRes = $this->deliverSigned($legacyConsumer, 'wh_legacy_valid_paid', [
            'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'operation_id' => self::OP_ID,
            'invoice_entity_id' => self::DOC_A_ID,
            'payment_status' => 'paid',
            'local_entity_ref' => 'sales.deal:01940000-0000-7000-8000-000000000012',
            'doc_number' => '183',
            'doc_date' => '2026-12-16',
            'total_net_minor' => 700000,
            'total_vat_minor' => 0,
            'total_gross_minor' => 700000,
            'currency' => 'RUB',
        ]);
        self::assertSame('paid', $validRes['external_status']);
        self::assertTrue($validRes['automation_triggered']);
        self::assertCount(1, $links);
        self::assertCount(1, $automations);
    }

    /**
     * @param list<ExternalEntityLink> $links
     * @param list<array<string, mixed>> $automations
     * @param list<array<string, mixed>> $refreshes
     * @param array<string, bool> $seen
     */
    private function makeConsumer(
        array &$links,
        array &$automations,
        array &$refreshes,
        array &$seen,
        bool $f3PilotProfile,
        ?string $expectedPublisher = null,
        ?\Closure $onRefresh = null,
    ): AiFinaReconciliationConsumer {
        $repo = new class($links) implements ExternalEntityLinkRepository
        {
            /** @param list<ExternalEntityLink> $links */
            public function __construct(public array &$links) {}

            public function upsert(ExternalEntityLink $link): ExternalEntityLink
            {
                $this->links[] = $link;

                return $link;
            }

            public function findByLocalEntityRef(string $accountId, string $companyId, string $localEntityRef): array
            {
                return [];
            }

            public function findByExternalEntityRefs(string $accountId, array $visibleCompanyIds, array $externalEntityRefs): array
            {
                return [];
            }
        };

        return new AiFinaReconciliationConsumer(
            db: $this->createStub(ConnectionInterface::class),
            entityLinks: $repo,
            webhookSigningSecret: self::SECRET,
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
            f3PilotProfile: $f3PilotProfile,
            reconciliationRefreshRequester: static function (array $payload) use (&$refreshes, $onRefresh): void {
                if ($onRefresh !== null) {
                    $onRefresh();
                }
                $refreshes[] = $payload;
            },
            knownScopeVerifier: static fn (string $accountId, string $companyId, ?string $publisher): bool => $accountId === self::ACCOUNT_ID && $companyId === self::COMPANY_A,
            expectedPublisher: $expectedPublisher,
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function deliverSigned(AiFinaReconciliationConsumer $consumer, string $webhookId, array $payload): array
    {
        $raw = (new JcsCanonicalizer())->canonicalizeValue($payload, true);
        $sig = 'v1,'.base64_encode(hash_hmac(
            'sha256',
            sprintf('%s.%d.%s', $webhookId, self::NOW_UNIX, $raw),
            self::SECRET,
            true,
        ));

        return $consumer->consumeSignedWebhook($raw, [
            'webhook-id' => $webhookId,
            'webhook-timestamp' => (string) self::NOW_UNIX,
            'webhook-signature' => $sig,
        ], self::NOW_UNIX);
    }
}
