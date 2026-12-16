<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Contracts;

use Closure;
use FlexCrm\Modules\Billing\Domain\ValueObjects\CheckoutOrder;

interface CheckoutOrderRepository
{
    /** @param Closure(): CheckoutOrder $create Called once inside the order transaction. */
    public function place(string $owner, string $key, string $inputHash, Closure $create): CheckoutOrder;

    public function get(string $owner, string $id): CheckoutOrder;

    /** @return list<CheckoutOrder> */
    public function recent(string $owner): array;

    /** Atomically records a single payment operation. Retries reuse its identity. */
    public function accept(string $owner, string $id, string $quoteHash, string $operationId): CheckoutOrder;
}
