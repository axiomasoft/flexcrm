<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Queue;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Infrastructure\Checkout\CheckoutSnapshotCipher;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\CheckoutTenantCartRepository;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * Asynchronous worker for `commerce.checkout.place` durable intents (S04/S05/S06).
 *
 * - Claims pending/uncertain intents under `crm_core_worker`.
 * - For `uncertain` intents: reconciles existing order by (cartId, checkoutKey) FIRST,
 *   even if the site release was deactivated or switched.
 * - For first-time `submitting` intents: checks that the original release is still active
 *   (cancels with `release_deactivated` if switched before first send), then calls
 *   Commerz `Checkout::place` with pinned `cartId`, `checkoutKey`, and `expectedQuoteDigest` (F7.8).
 * - Settles via `crm.settle_operation_intent_v1` with fencing token CAS.
 */
final readonly class CheckoutOrderWorker
{
    public const string OPERATION_TYPE = CheckoutTenantCartRepository::OPERATION_KIND;

    private CheckoutSnapshotCipher $cipher;

    public function __construct(?CheckoutSnapshotCipher $cipher = null)
    {
        $this->cipher = $cipher ?? new CheckoutSnapshotCipher();
    }

    /**
     * Process a single claimed `commerce.checkout.place` intent.
     *
     * @param array{
     *   operationId: string,
     *   subjectId: string,
     *   state: string,
     *   leaseToken: string,
     *   fencingToken: int,
     *   requestDigest: string,
     *   idemKey: string,
     *   payload: array<string, mixed>,
     *   reconcileOnly?: bool
     * } $claimed
     * @param Closure(string $cartId, string $checkoutKey, string $expectedQuoteDigest, array<string, mixed> $snapshot): array{orderId: string, receiptDigest?: string} $placeOrder
     * @param (Closure(string $cartId, string $checkoutKey): ?array{orderId: string, receiptDigest?: string})|null $reconcileOrder
     * @return array{settled: bool, outcome: string, resultRef: ?string, errorCode: ?string}
     */
    public function processClaimed(
        ConnectionInterface $db,
        string $accountId,
        string $companyId,
        array $claimed,
        Closure $placeOrder,
        ?Closure $reconcileOrder = null,
    ): array {
        $operationId = $claimed['operationId'];
        $cartId = $claimed['subjectId'];
        $outer = $claimed['payload'];
        $checkoutKey = 'checkout-place:'.$operationId;
        $quoteDigest = (string) ($outer['quoteDigest'] ?? '');
        $releaseId = strtolower((string) ($outer['releaseId'] ?? ''));
        $storeId = strtolower((string) ($outer['storeId'] ?? ''));
        $isUncertain = ($claimed['state'] ?? '') === 'uncertain' || (bool) ($claimed['reconcileOnly'] ?? false);

        $snapshot = $this->cipher->unseal(
            $accountId,
            $companyId,
            $claimed['requestDigest'],
            $claimed['idemKey'],
            $outer,
        );

        // If uncertain (send may have happened), reconcile by (cartId, checkoutKey) FIRST even if release changed
        if ($isUncertain && $reconcileOrder !== null) {
            $existing = $reconcileOrder($cartId, $checkoutKey);
            if ($existing !== null) {
                $settled = $this->settle(
                    $db,
                    $accountId,
                    $companyId,
                    $claimed,
                    'succeeded',
                    $existing['orderId'],
                    $existing['receiptDigest'] ?? 'jcs-sha256-v1:'.hash('sha256', $existing['orderId']),
                    null,
                );

                return ['settled' => $settled, 'outcome' => 'succeeded', 'resultRef' => $existing['orderId'], 'errorCode' => null];
            }
        }

        // Before first PlaceOrder, verify the original release is still active (never switch to a newer release!)
        $siteId = strtolower((string) ($snapshot['siteId'] ?? ''));
        if (!$isUncertain && $siteId !== '' && !$this->isReleaseStillActive($db, $companyId, $siteId, $releaseId, $storeId)) {
            $settled = $this->settle($db, $accountId, $companyId, $claimed, 'cancelled', null, 'jcs-sha256-v1:'.hash('sha256', 'release_deactivated:'.$operationId), 'release_deactivated');

            return ['settled' => $settled, 'outcome' => 'cancelled', 'resultRef' => null, 'errorCode' => 'release_deactivated'];
        }

        try {
            $placed = $placeOrder($cartId, $checkoutKey, $quoteDigest, $snapshot);
            $settled = $this->settle(
                $db,
                $accountId,
                $companyId,
                $claimed,
                'succeeded',
                $placed['orderId'],
                $placed['receiptDigest'] ?? 'jcs-sha256-v1:'.hash('sha256', $placed['orderId']),
                null,
            );

            return ['settled' => $settled, 'outcome' => 'succeeded', 'resultRef' => $placed['orderId'], 'errorCode' => null];
        } catch (DomainProblem $e) {
            $errorCode = $e->errorCode === 'commerce.quote_breakdown_changed'
                ? 'quote_breakdown_changed'
                : $e->errorCode;
            $settled = $this->settle($db, $accountId, $companyId, $claimed, 'failed', null, 'jcs-sha256-v1:'.hash('sha256', $errorCode.':'.$operationId), $errorCode);

            return ['settled' => $settled, 'outcome' => 'failed', 'resultRef' => null, 'errorCode' => $errorCode];
        } catch (Throwable) {
            $settled = $this->settle($db, $accountId, $companyId, $claimed, 'uncertain', null, null, 'checkout_uncertain', 30);

            return ['settled' => $settled, 'outcome' => 'uncertain', 'resultRef' => null, 'errorCode' => 'checkout_uncertain'];
        }
    }

    private function isReleaseStillActive(
        ConnectionInterface $db,
        string $companyId,
        string $siteId,
        string $releaseId,
        string $storeId,
    ): bool {
        $row = $db->selectOne(
            'SELECT s.active_release_id AS "activeReleaseId", b.store_id AS "storeId"'
            .' FROM sites.sites s'
            .' JOIN sites.store_bindings b'
            .'   ON b.company_id = s.company_id AND b.site_id = s.id AND b.release_id = s.active_release_id'
            .' WHERE s.company_id = ?::uuid AND s.id = ?::uuid',
            [$companyId, $siteId],
        );

        return $row !== null
            && strtolower((string) $row->activeReleaseId) === $releaseId
            && strtolower((string) $row->storeId) === $storeId;
    }

    /**
     * @param array{operationId: string, state: string, leaseToken: string, fencingToken: int} $claimed
     */
    private function settle(
        ConnectionInterface $db,
        string $accountId,
        string $companyId,
        array $claimed,
        string $outcome,
        ?string $resultRef,
        ?string $receiptDigest,
        ?string $errorCode,
        ?int $retryDelaySeconds = null,
    ): bool {
        $binding = $db->selectOne('SELECT incarnation, recovery_generation FROM public.tenant_binding LIMIT 1');
        $incarnation = (string) $binding->incarnation;
        $generation = (string) $binding->recovery_generation;

        $expectedState = $claimed['state'] === 'pending' ? 'submitting' : $claimed['state'];

        $ok = $db->scalar(
            'SELECT crm.settle_operation_intent_v1(?::uuid, ?::uuid, ?, ?::uuid, ?, ?::uuid, ?::bigint, ?, ?::uuid, ?, ?, ?::integer, ?::text, ?::text)',
            [
                $accountId,
                $companyId,
                self::OPERATION_TYPE,
                $claimed['operationId'],
                $expectedState,
                $claimed['leaseToken'],
                $claimed['fencingToken'],
                $outcome,
                $resultRef,
                $receiptDigest,
                $errorCode,
                $retryDelaySeconds,
                $incarnation,
                $generation,
            ],
        );

        return (bool) $ok;
    }
}
