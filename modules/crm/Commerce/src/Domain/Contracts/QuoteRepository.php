<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Contracts;

use FlexCrm\Modules\Commerce\Domain\Entities\CommercialQuote;

/**
 * Persistence contract for B2B commercial quotes (`commerce.quotes`, `commerce.quote_line_items`).
 */
interface QuoteRepository
{
    public function findById(string $companyId, string $quoteId): ?CommercialQuote;

    public function findForUpdate(string $companyId, string $quoteId): ?CommercialQuote;

    public function findPrimaryForDeal(string $companyId, string $dealId): ?CommercialQuote;

    public function save(CommercialQuote $quote): CommercialQuote;

    public function saveWithVersion(CommercialQuote $quote, int $expectedVersion): CommercialQuote;
}
