<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Payment;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use InvalidArgumentException;
use RuntimeException;

/**
 * Deterministic simulated payment gateway for F8.4 payment initiation,
 * signed Wire callbacks (with dedicated principal), and refund reconciliation.
 */
final class SimulatedPaymentGateway
{
    public const string GATEWAY_CODE = 'simulated_gateway';
    public const string CALLBACK_PRINCIPAL = 'payment-simulator';
    public const int REDIRECT_TTL_SECONDS = 900;

    /** @var array<string, array<string, mixed>> */
    private array $paymentsByIdemKey = [];

    /** @var array<string, array<string, mixed>> */
    private array $paymentsByExternalId = [];

    /** @var array<string, array<string, mixed>> */
    private array $refundsByIdemKey = [];

    /** @var array<string, array<string, mixed>> */
    private array $refundsByExternalId = [];

    private bool $simulateUncertainOnNextRefund = false;
    private int $refundIssueCalls = 0;

    public function __construct(
        private readonly JcsCanonicalizer $jcs = new JcsCanonicalizer(),
        private readonly string $signingSecret = 'flexcrm-simulated-payment-secret-v1',
    ) {}

    /**
     * @return list<string>
     */
    public function allowedMethodsFor(int $amountMinor, string $currency, string $storeId, ?string $deliveryMethod = null): array
    {
        if ($amountMinor <= 0 || strlen($currency) !== 3 || $storeId === '') {
            throw CommerceProblems::invalid();
        }
        $methods = ['card', 'sbp'];
        if ($deliveryMethod !== 'pickup_only') {
            $methods[] = 'invoice_b2b';
        }

        return $methods;
    }

    /**
     * Initiates a payment attempt and returns a short-lived redirect URL.
     *
     * @return array{
     *   attemptId: string,
     *   externalPaymentId: string,
     *   paymentReference: string,
     *   gateway: string,
     *   status: string,
     *   actionUrl: string,
     *   expiresAt: string,
     *   amountMinor: int,
     *   currency: string
     * }
     */
    public function initiate(
        string $orderId,
        string $storeId,
        int $amountMinor,
        string $currency,
        string $method,
        string $idempotencyKey,
        ?DateTimeImmutable $now = null,
    ): array {
        if ($amountMinor <= 0 || $orderId === '' || $storeId === '' || $idempotencyKey === '') {
            throw CommerceProblems::invalid();
        }
        if (isset($this->paymentsByIdemKey[$idempotencyKey])) {
            return $this->paymentsByIdemKey[$idempotencyKey];
        }

        $now ??= new DateTimeImmutable();
        $attemptId = UuidV7::generate();
        $externalId = 'sim_pay_'.substr(hash('sha256', $idempotencyKey), 0, 20);
        $reference = 'PAY-'.strtoupper(substr(hash('sha256', $orderId.':'.$idempotencyKey), 0, 12));
        $expiresAt = $now->modify('+'.self::REDIRECT_TTL_SECONDS.' seconds')->format(DATE_ATOM);
        $token = hash_hmac('sha256', $attemptId.'|'.$expiresAt, $this->signingSecret);

        $record = [
            'attemptId' => $attemptId,
            'externalPaymentId' => $externalId,
            'paymentReference' => $reference,
            'gateway' => self::GATEWAY_CODE,
            'method' => $method,
            'status' => 'requires_action',
            'actionUrl' => sprintf('/pay/sim/%s?token=%s&exp=%d', $attemptId, $token, $now->getTimestamp() + self::REDIRECT_TTL_SECONDS),
            'expiresAt' => $expiresAt,
            'orderId' => strtolower($orderId),
            'storeId' => strtolower($storeId),
            'amountMinor' => $amountMinor,
            'currency' => strtoupper($currency),
        ];

        $this->paymentsByIdemKey[$idempotencyKey] = $record;
        $this->paymentsByExternalId[$externalId] = $record;

        return $record;
    }

    /**
     * Issues a refund at the simulated provider.
     * When simulateUncertainOnNextRefund is enabled, records the refund remotely
     * but throws a transport timeout so the worker must reconcile by original operationId.
     *
     * @return array{
     *   externalRefundId: string,
     *   refundReference: string,
     *   gateway: string,
     *   status: string,
     *   amountMinor: int,
     *   currency: string
     * }
     */
    public function issueRefund(
        string $orderId,
        string $paymentId,
        int $amountMinor,
        string $currency,
        string $idempotencyKey,
    ): array {
        if ($amountMinor <= 0 || $orderId === '' || $paymentId === '' || $idempotencyKey === '') {
            throw CommerceProblems::invalid();
        }
        $this->refundIssueCalls++;

        if (isset($this->refundsByIdemKey[$idempotencyKey])) {
            return $this->refundsByIdemKey[$idempotencyKey];
        }

        $externalId = 'sim_ref_'.substr(hash('sha256', $idempotencyKey), 0, 20);
        $reference = 'REF-'.strtoupper(substr(hash('sha256', $paymentId.':'.$idempotencyKey), 0, 12));

        $record = [
            'externalRefundId' => $externalId,
            'refundReference' => $reference,
            'gateway' => self::GATEWAY_CODE,
            'orderId' => strtolower($orderId),
            'paymentId' => strtolower($paymentId),
            'status' => 'succeeded',
            'amountMinor' => $amountMinor,
            'currency' => strtoupper($currency),
            'idempotencyKey' => $idempotencyKey,
        ];

        $this->refundsByIdemKey[$idempotencyKey] = $record;
        $this->refundsByExternalId[$externalId] = $record;

        if ($this->simulateUncertainOnNextRefund) {
            $this->simulateUncertainOnNextRefund = false;
            throw new RuntimeException('Simulated gateway response lost after remote commit.');
        }

        return $record;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function reconcilePaymentByIdempotencyKey(string $idempotencyKey): ?array
    {
        return $this->paymentsByIdemKey[$idempotencyKey] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function reconcileRefundByIdempotencyKey(string $idempotencyKey): ?array
    {
        return $this->refundsByIdemKey[$idempotencyKey] ?? null;
    }

    public function setSimulateUncertainOnNextRefund(bool $enabled): void
    {
        $this->simulateUncertainOnNextRefund = $enabled;
    }

    public function refundIssueCalls(): int
    {
        return $this->refundIssueCalls;
    }

    /**
     * Signs a callback payload with RFC 8785 JCS canonicalization (S02).
     *
     * @param array<string, mixed> $payload
     */
    public function signCallback(array $payload): string
    {
        try {
            ZeroFloatAssertion::assertNoFloatsRecursive($payload);
        } catch (InvalidArgumentException) {
            throw CommerceProblems::invalid();
        }
        $canonical = $this->jcs->canonicalizeValue((object) $payload, zeroFloat: true);

        return hash_hmac('sha256', $canonical, $this->signingSecret);
    }

    /**
     * Verifies a signed Wire callback payload and dedicated simulator principal.
     *
     * @param array<string, mixed> $payload
     */
    public function verifyCallback(string $principal, array $payload, string $signature): bool
    {
        if ($principal !== self::CALLBACK_PRINCIPAL || $signature === '') {
            return false;
        }
        $expected = $this->signCallback($payload);

        return hash_equals($expected, $signature);
    }
}
