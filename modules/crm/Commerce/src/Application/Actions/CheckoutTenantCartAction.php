<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexCrm\Modules\Commerce\Application\Dtos\CheckoutTenantCartInput;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\CheckoutTenantCartRepository;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

/**
 * Public storefront checkout intake (`commerce.public.checkout`).
 *
 * Persists a Custody-sealed durable intent in `crm.operation_intents` (`commerce.checkout.place`)
 * and returns 202 with an opaque authenticated order receipt.
 */
#[Operation(id: 'commerce.public.checkout', transactional: false, summary: 'Accept a public storefront checkout and enqueue a sealed order placement intent.')]
final readonly class CheckoutTenantCartAction
{
    public function __construct(private CheckoutTenantCartRepository $repository = new CheckoutTenantCartRepository()) {}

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
    public function execute(
        ConnectionInterface $db,
        string $accountId,
        string $companyId,
        string $siteId,
        string $storeId,
        string $sessionHash,
        CheckoutTenantCartInput $input,
        ?int $nowTs = null,
    ): array {
        return $this->repository->acceptCheckout(
            $db,
            $accountId,
            $companyId,
            $siteId,
            $storeId,
            $sessionHash,
            $input,
            $nowTs,
        );
    }
}
