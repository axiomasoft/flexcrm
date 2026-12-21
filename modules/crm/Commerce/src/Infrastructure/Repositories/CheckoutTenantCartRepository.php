<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Repositories;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Application\Dtos\CheckoutTenantCartInput;
use FlexCrm\Modules\Commerce\Infrastructure\Checkout\CheckoutSnapshotCipher;
use FlexCrm\Modules\Commerce\Infrastructure\Checkout\QuoteReceiptCodec;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use PDOException;

/**
 * Durable intent repository for `commerce.checkout.place` backed by `crm.operation_intents`.
 *
 * Implements the replay-first protocol (specs/api/carriers.md#quote):
 * - Verifies quote token authenticity & scope binding (allowing expired token for replay).
 * - Calls `crm.replay_operation_intent_v1` BEFORE checking expiry, active release, or Custody sealing.
 * - On replay hit: returns the original operationId and receipt bound to the original releaseId
 *   without touching the sealed payload or nonce.
 * - On new checkout: validates expiry, destination, active release, seals via Custody, and enqueues.
 */
final readonly class CheckoutTenantCartRepository
{
    public const string OPERATION_KIND = 'commerce.checkout.place';
    private const int RECEIPT_TTL_SECONDS = 86400 * 7;

    private QuoteReceiptCodec $codec;
    private CheckoutSnapshotCipher $cipher;
    private JcsCanonicalizer $jcs;

    public function __construct(
        ?QuoteReceiptCodec $codec = null,
        ?CheckoutSnapshotCipher $cipher = null,
        ?JcsCanonicalizer $jcs = null,
    ) {
        $this->codec = $codec ?? new QuoteReceiptCodec();
        $this->cipher = $cipher ?? new CheckoutSnapshotCipher();
        $this->jcs = $jcs ?? new JcsCanonicalizer();
    }

    /**
     * @return array{
     *   operationId: string,
     *   receipt: string,
     *   status: string,
     *   statusUrl: string,
     *   releaseId: string,
     *   replayed: bool
     * }
     */
    public function acceptCheckout(
        ConnectionInterface $db,
        string $accountId,
        string $companyId,
        string $siteId,
        string $storeId,
        string $sessionHash,
        CheckoutTenantCartInput $input,
        ?int $nowTs = null,
    ): array {
        $aad = QuoteReceiptCodec::buildAad($accountId, $companyId, $storeId, $sessionHash);

        // Step 1: Always verify cryptographic authenticity and scope binding (allowExpired=true for replay!)
        $quoteClaims = $this->codec->decodeQuote($input->quoteRef, $aad, allowExpired: true, nowTs: $nowTs);
        $this->assertQuoteScope($quoteClaims, $accountId, $companyId, $storeId, $sessionHash);

        $requestDigest = $input->canonicalDigest($this->jcs);
        $idemKey = self::buildInternalIdemKey($accountId, $companyId, $storeId, $sessionHash, $input->idempotencyKey);
        [$incarnation, $generation] = $this->readTenantBinding($db);

        // Step 2: Replay-first BEFORE checking expiry, active release, or Custody sealing
        $replayed = $this->replayIntent($db, $accountId, $companyId, $idemKey, $requestDigest, $incarnation, $generation);
        if ($replayed !== null) {
            $originalReleaseId = strtolower((string) $quoteClaims['releaseId']);
            $receipt = $this->issueReceipt($accountId, $companyId, $storeId, $originalReleaseId, $sessionHash, $replayed['operationId'], $nowTs);

            return [
                'operationId' => $replayed['operationId'],
                'receipt' => $receipt,
                'status' => self::mapPublicStatus($replayed['state']),
                'statusUrl' => '/api/v1/public/store/orders/'.urlencode($receipt),
                'releaseId' => $originalReleaseId,
                'replayed' => true,
            ];
        }

        // Step 3: New checkout — validate expiry, version, amount, currency, payerType, destination, active release
        $this->codec->decodeQuote($input->quoteRef, $aad, allowExpired: false, nowTs: $nowTs);

        if ((int) ($quoteClaims['quoteVersion'] ?? 0) !== $input->quoteVersion) {
            throw new DomainProblem(ProblemCategory::Conflict, 'commerce.quote_version_mismatch', 'Cart changed; request a new quote.');
        }
        if ((int) ($quoteClaims['totalMinor'] ?? -1) !== $input->acceptedAmountMinor
            || strtoupper((string) ($quoteClaims['currency'] ?? '')) !== $input->currency) {
            throw new DomainProblem(ProblemCategory::Conflict, 'commerce.quote_amount_changed', 'Accepted amount or currency does not match the quote.');
        }
        if ((string) ($quoteClaims['payerType'] ?? '') !== $input->payerType) {
            throw new DomainProblem(ProblemCategory::Conflict, 'commerce.quote_payer_changed', 'Payer type does not match the quote.');
        }

        $expectedDeliveryOption = $quoteClaims['deliveryOption'] ?? null;
        $expectedDestRef = $quoteClaims['destinationRef'] ?? null;
        if ($expectedDeliveryOption !== null || $expectedDestRef !== null) {
            $givenOption = $input->deliveryInput['optionRef'] ?? null;
            $givenDestRef = $input->deliveryInput['destinationRef'] ?? null;
            if ($givenOption !== $expectedDeliveryOption || $givenDestRef !== $expectedDestRef) {
                throw new DomainProblem(ProblemCategory::Conflict, 'commerce.quote_destination_changed', 'Delivery option or destination changed; request a new quote.');
            }
        }

        $releaseId = strtolower((string) $quoteClaims['releaseId']);
        $this->assertActiveReleaseMatches($db, $companyId, $siteId, $releaseId, $storeId);

        $cartId = strtolower((string) $quoteClaims['cartId']);
        $quoteDigest = strtolower((string) $quoteClaims['quoteDigest']);

        // Step 4: Seal sensitive snapshot with Custody-backed cipher (16 KiB limit enforced inside)
        $sealedPayload = $this->cipher->seal(
            accountId: $accountId,
            companyId: $companyId,
            storeId: $storeId,
            releaseId: $releaseId,
            sessionHash: $sessionHash,
            cartId: $cartId,
            quoteDigest: $quoteDigest,
            requestDigest: $requestDigest,
            idemKey: $idemKey,
            sensitiveSnapshot: [
                'acceptedAmountMinor' => $input->acceptedAmountMinor,
                'consent' => $input->consent,
                'contact' => $input->contact,
                'currency' => $input->currency,
                'deliveryInput' => $input->deliveryInput,
                'destinationHash' => $quoteClaims['destinationHash'] ?? null,
                'payerType' => $input->payerType,
                'quoteDigest' => $quoteDigest,
                'quoteVersion' => $input->quoteVersion,
                'siteId' => strtolower($siteId),
            ],
        );

        // Step 5: Persist durable intent atomically in crm.operation_intents
        try {
            $row = $db->transaction(static function () use (
                $db,
                $accountId,
                $companyId,
                $cartId,
                $idemKey,
                $requestDigest,
                $sealedPayload,
                $incarnation,
                $generation,
            ): object {
                $payloadJson = json_encode($sealedPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                return $db->selectOne(
                    'SELECT operation_id AS "operationId", state, updated_at AS "updatedAt"'
                    .' FROM crm.enqueue_operation_intent_v1(?::uuid, ?::uuid, ?, ?::uuid, ?, ?, ?::jsonb, NULL, ?::text, ?::text)',
                    [
                        $accountId,
                        $companyId,
                        self::OPERATION_KIND,
                        $cartId,
                        $idemKey,
                        $requestDigest,
                        $payloadJson,
                        $incarnation,
                        $generation,
                    ],
                );
            });
        } catch (QueryException|PDOException $e) {
            // Concurrent enqueue race with same K: rollback completed, replay to resolve winner
            $concurrent = $this->replayIntent($db, $accountId, $companyId, $idemKey, $requestDigest, $incarnation, $generation);
            if ($concurrent !== null) {
                $receipt = $this->issueReceipt($accountId, $companyId, $storeId, $releaseId, $sessionHash, $concurrent['operationId'], $nowTs);

                return [
                    'operationId' => $concurrent['operationId'],
                    'receipt' => $receipt,
                    'status' => self::mapPublicStatus($concurrent['state']),
                    'statusUrl' => '/api/v1/public/store/orders/'.urlencode($receipt),
                    'releaseId' => $releaseId,
                    'replayed' => true,
                ];
            }
            if ($e->getCode() === 'P0001') {
                throw new DomainProblem(ProblemCategory::Conflict, 'commerce.checkout_idempotency_conflict', 'Idempotency key reused with different checkout payload.', previous: $e);
            }
            throw $e;
        }

        $operationId = strtolower((string) $row->operationId);
        $receipt = $this->issueReceipt($accountId, $companyId, $storeId, $releaseId, $sessionHash, $operationId, $nowTs);

        return [
            'operationId' => $operationId,
            'receipt' => $receipt,
            'status' => self::mapPublicStatus((string) $row->state),
            'statusUrl' => '/api/v1/public/store/orders/'.urlencode($receipt),
            'releaseId' => $releaseId,
            'replayed' => false,
        ];
    }

    /**
     * @return array{operationId: string, subjectId: string, state: string, resultRef: ?string, errorCode: ?string, nextCheckAt: ?string}|null
     */
    public function readOperationStatus(
        ConnectionInterface $db,
        string $accountId,
        string $companyId,
        string $operationId,
    ): ?array {
        [$incarnation, $generation] = $this->readTenantBinding($db);

        $row = $db->selectOne(
            'SELECT operation_id AS "operationId", subject_id AS "subjectId", state,'
            .' result_ref AS "resultRef", error_code AS "errorCode", next_check_at AS "nextCheckAt"'
            .' FROM crm.read_operation_intent_v1(?::uuid, ?::uuid, ?, ?::uuid, ?::text, ?::text)',
            [$accountId, $companyId, self::OPERATION_KIND, $operationId, $incarnation, $generation],
        );

        if ($row === null) {
            return null;
        }

        return [
            'operationId' => strtolower((string) $row->operationId),
            'subjectId' => strtolower((string) $row->subjectId),
            'state' => (string) $row->state,
            'resultRef' => $row->resultRef !== null ? (string) $row->resultRef : null,
            'errorCode' => $row->errorCode !== null ? (string) $row->errorCode : null,
            'nextCheckAt' => $row->nextCheckAt !== null ? (string) $row->nextCheckAt : null,
        ];
    }

    public static function buildInternalIdemKey(
        string $accountId,
        string $companyId,
        string $storeId,
        string $sessionHash,
        string $clientIdemKey,
    ): string {
        return 'checkout:v1:'.hash('sha256', implode('|', [
            strtolower($accountId),
            strtolower($companyId),
            strtolower($storeId),
            strtolower($sessionHash),
            $clientIdemKey,
        ]));
    }

    public static function mapPublicStatus(string $intentState): string
    {
        return match ($intentState) {
            'pending', 'submitting' => 'pending',
            'succeeded' => 'placed',
            'failed', 'cancelled' => 'failed',
            'uncertain' => 'uncertain',
            default => 'pending',
        };
    }

    /**
     * @return array{operationId: string, subjectId: string, state: string, resultRef: ?string, errorCode: ?string}|null
     */
    private function replayIntent(
        ConnectionInterface $db,
        string $accountId,
        string $companyId,
        string $idemKey,
        string $requestDigest,
        string $incarnation,
        string $generation,
    ): ?array {
        try {
            $row = $db->selectOne(
                'SELECT operation_id AS "operationId", subject_id AS "subjectId", state,'
                .' result_ref AS "resultRef", error_code AS "errorCode"'
                .' FROM crm.replay_operation_intent_v1(?::uuid, ?::uuid, ?, ?, ?, ?::text, ?::text)',
                [$accountId, $companyId, self::OPERATION_KIND, $idemKey, $requestDigest, $incarnation, $generation],
            );
        } catch (QueryException|PDOException $e) {
            if ($e->getCode() === 'P0001') {
                throw new DomainProblem(ProblemCategory::Conflict, 'commerce.checkout_idempotency_conflict', 'Idempotency key reused with different checkout payload.', previous: $e);
            }
            throw $e;
        }

        if ($row === null) {
            return null;
        }

        return [
            'operationId' => strtolower((string) $row->operationId),
            'subjectId' => strtolower((string) $row->subjectId),
            'state' => (string) $row->state,
            'resultRef' => $row->resultRef !== null ? (string) $row->resultRef : null,
            'errorCode' => $row->errorCode !== null ? (string) $row->errorCode : null,
        ];
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function assertQuoteScope(
        array $claims,
        string $accountId,
        string $companyId,
        string $storeId,
        string $sessionHash,
    ): void {
        if (strtolower((string) ($claims['accountId'] ?? '')) !== strtolower($accountId)
            || strtolower((string) ($claims['companyId'] ?? '')) !== strtolower($companyId)
            || strtolower((string) ($claims['storeId'] ?? '')) !== strtolower($storeId)
            || strtolower((string) ($claims['sessionHash'] ?? '')) !== strtolower($sessionHash)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'commerce.quote_scope_mismatch', 'Quote does not belong to this store or session.');
        }
    }

    private function assertActiveReleaseMatches(
        ConnectionInterface $db,
        string $companyId,
        string $siteId,
        string $releaseId,
        string $storeId,
    ): void {
        $row = $db->selectOne(
            'SELECT s.active_release_id AS "activeReleaseId", b.store_id AS "storeId"'
            .' FROM sites.sites s'
            .' JOIN sites.store_bindings b'
            .'   ON b.company_id = s.company_id AND b.site_id = s.id AND b.release_id = s.active_release_id'
            .' WHERE s.company_id = ?::uuid AND s.id = ?::uuid',
            [$companyId, $siteId],
        );

        if ($row === null
            || strtolower((string) $row->activeReleaseId) !== strtolower($releaseId)
            || strtolower((string) $row->storeId) !== strtolower($storeId)) {
            throw new DomainProblem(ProblemCategory::Conflict, 'commerce.release_changed', 'Site release or store binding has changed; request a new quote.');
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function readTenantBinding(ConnectionInterface $db): array
    {
        $row = $db->selectOne('SELECT incarnation, recovery_generation FROM public.tenant_binding LIMIT 1');
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::Internal, 'commerce.tenant_binding_missing', 'Tenant binding record not found.');
        }

        return [(string) $row->incarnation, (string) $row->recovery_generation];
    }

    private function issueReceipt(
        string $accountId,
        string $companyId,
        string $storeId,
        string $releaseId,
        string $sessionHash,
        string $operationId,
        ?int $nowTs = null,
    ): string {
        $aad = QuoteReceiptCodec::buildAad($accountId, $companyId, $storeId, $sessionHash);
        $now = $nowTs ?? time();

        return $this->codec->encodeReceipt([
            'operationId' => strtolower($operationId),
            'accountId' => strtolower($accountId),
            'companyId' => strtolower($companyId),
            'storeId' => strtolower($storeId),
            'releaseId' => strtolower($releaseId),
            'sessionHash' => strtolower($sessionHash),
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $now + self::RECEIPT_TTL_SECONDS),
        ], $aad);
    }
}
