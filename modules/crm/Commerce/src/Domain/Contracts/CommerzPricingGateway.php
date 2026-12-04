<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Contracts;

/**
 * ACL Contract 2/5 isolating `axiomasoft/commerz` price lists and unit price resolution.
 */
interface CommerzPricingGateway
{
    /**
     * @return array{
     *     variant_id: string,
     *     unit_minor: int,
     *     currency: string,
     *     discount_minor: int,
     *     price_list_id: ?string,
     * }
     */
    public function resolvePrice(
        string $companyId,
        string $variantId,
        string $qtyFixed6,
        string $currency = 'RUB',
        ?string $priceListId = null,
        ?string $customerRef = null,
    ): array;
}
