<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Services;

use FlexCrm\Modules\Commerce\Contracts\QuoteDealSyncPort;
use FlexCrm\Modules\Commerce\Contracts\TenantCommercePort;
use FlexCrm\Modules\Commerce\Domain\StoreScopeGuard;
use FlexCrm\Modules\Commerce\Domain\TenantCommerceException;

final readonly class B2bQuoteWorkflowHandler
{
    public function __construct(
        private TenantCommercePort $commerce,
        private StoreScopeGuard $scope,
        private QuoteDealSyncPort $deals,
    ) {}

    public function execute(array $store, string $operation, ?string $id, array $input): array
    {
        if ($operation === 'list') {
            return $this->commerce->listRecords($store, $input['quote_kind'] ?? 'quote_request', $input['after'] ?? null);
        }
        if ($operation === 'show') {
            foreach (['quote_request', 'staged_quote', 'negotiated_quote'] as $kind) {
                $quote = $this->commerce->findRecord($store, $kind, $id);
                if ($quote !== null) {
                    return $quote;
                }
            }

            throw TenantCommerceException::missing();
        }
        $kind = match ($operation) {
            'stage', 'cancel' => 'quote_request',
            'update', 'approve' => 'staged_quote',
            'renegotiate' => 'negotiated_quote',
            'request' => null,
            default => throw TenantCommerceException::invalid(),
        };
        $quote = $kind === null ? null : $this->scope->requireRecord($store, $kind, $id, lock: true);
        $deal = $kind === null ? $input['deal_id'] : $this->commerce->linkedDeal($store, $kind, $id);
        if ($deal === null) {
            throw TenantCommerceException::missing();
        }
        if ($kind === null) {
            $terms = $this->deals->fxTerms($store, $deal);
            if ($terms['status'] !== 'open' || $terms['commerz_order_id'] !== null || $terms['currency'] !== ($input['currency'] ?? $store['default_currency'])) {
                throw TenantCommerceException::conflict();
            }
        }
        $result = $this->commerce->changeQuote($store, $operation, $quote, $input);
        $this->commerce->linkQuote($store, $result['kind'], $result['id'], $deal);

        $event = match ($operation) {
            'request' => 'commerce.quote.requested',
            'stage', 'renegotiate' => 'commerce.quote.staged',
            'approve' => 'commerce.quote.approved',
            default => null,
        };
        if ($event !== null) {
            $this->commerce->publish($event, 'quote', $result['id'], 1, ['deal_id' => $deal, 'quote_kind' => $result['kind']]);
        }

        return $result;
    }
}
