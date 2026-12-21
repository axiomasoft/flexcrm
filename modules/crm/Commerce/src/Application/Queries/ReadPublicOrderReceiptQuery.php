<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Infrastructure\Checkout\QuoteReceiptCodec;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\CheckoutTenantCartRepository;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

/**
 * Public order receipt status query (`commerce.public.order_status`).
 *
 * Re-authorizes the opaque receipt against the current verified host/store/sessionHash
 * and returns a safe status projection without leaking internal CRM IDs or PII.
 */
#[Operation(id: 'commerce.public.order_status', transactional: false, summary: 'Read public order checkout status by opaque authenticated receipt.')]
final readonly class ReadPublicOrderReceiptQuery
{
    private QuoteReceiptCodec $codec;
    private CheckoutTenantCartRepository $repository;

    public function __construct(
        ?QuoteReceiptCodec $codec = null,
        ?CheckoutTenantCartRepository $repository = null,
    ) {
        $this->codec = $codec ?? new QuoteReceiptCodec();
        $this->repository = $repository ?? new CheckoutTenantCartRepository($this->codec);
    }

    /**
     * @return array{
     *   status: string,
     *   reasonCode: ?string,
     *   releaseId: string,
     *   nextCheckAt: ?string
     * }
     */
    public function execute(
        ConnectionInterface $db,
        string $accountId,
        string $companyId,
        string $storeId,
        string $sessionHash,
        string $receiptToken,
        ?int $nowTs = null,
    ): array {
        $aad = QuoteReceiptCodec::buildAad($accountId, $companyId, $storeId, $sessionHash);

        try {
            $claims = $this->codec->decodeReceipt($receiptToken, $aad, $nowTs);
        } catch (DomainProblem) {
            throw new DomainProblem(ProblemCategory::NotFound, 'commerce.order_receipt_not_found', 'Order receipt not found.');
        }

        if (strtolower((string) ($claims['accountId'] ?? '')) !== strtolower($accountId)
            || strtolower((string) ($claims['companyId'] ?? '')) !== strtolower($companyId)
            || strtolower((string) ($claims['storeId'] ?? '')) !== strtolower($storeId)
            || strtolower((string) ($claims['sessionHash'] ?? '')) !== strtolower($sessionHash)) {
            throw new DomainProblem(ProblemCategory::NotFound, 'commerce.order_receipt_not_found', 'Order receipt not found.');
        }

        $operationId = strtolower((string) ($claims['operationId'] ?? ''));
        $op = $this->repository->readOperationStatus($db, $accountId, $companyId, $operationId);
        if ($op === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'commerce.order_receipt_not_found', 'Order receipt not found.');
        }

        return [
            'status' => CheckoutTenantCartRepository::mapPublicStatus($op['state']),
            'reasonCode' => $op['errorCode'],
            'releaseId' => strtolower((string) ($claims['releaseId'] ?? '')),
            'nextCheckAt' => $op['nextCheckAt'],
        ];
    }
}
