<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexCrm\Modules\Commerce\Application\Dtos\PrepareDealQuoteInput;
use FlexCrm\Modules\Commerce\Application\Services\B2bQuoteWorkflowHandler;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PrepareDealQuoteRepository;

final readonly class PrepareDealQuoteAction
{
    public function __construct(
        private PrepareDealQuoteRepository $deals,
        private B2bQuoteWorkflowHandler $workflow,
    ) {}

    /** @return array<string, mixed> */
    public function execute(array $store, PrepareDealQuoteInput $input): array
    {
        $deal = $this->deals->requireOpenDeal($store, $input->dealId, $input->dealVersion);
        $currency = $input->currency ?? $store['default_currency'];
        if ($deal['currency'] !== $currency) {
            throw CommerceProblems::conflict();
        }

        $quote = $this->workflow->execute($store, 'request', null, $input->toWorkflowInput());
        $quote['deal_id'] = $deal['id'];
        $quote['deal_version'] = $deal['version'];
        $quote['revision_token'] = (string) $quote['id'];

        return $quote;
    }
}
