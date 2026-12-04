<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\DealRepository;
use FlexCrm\Modules\Sales\Domain\Entities\DealQuoteSnapshot;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class SyncDealQuoteSnapshotInput
{
    public function __construct(
        public string $dealId,
        public string $commerceQuoteId,
        public int $quoteVersion,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public string $currency = 'RUB',
        public string $snapshotJson = '{}',
    ) {}
}

final readonly class SyncDealQuoteSnapshotOutput
{
    public function __construct(
        public string $snapshotId,
        public string $dealId,
        public string $commerceQuoteId,
        public int $quoteVersion,
        public int $totalGrossMinor,
        public string $currency,
    ) {}
}

/**
 * Internal event handler consuming `commerce.quote.synced.v1` to update `sales.deal_quote_snapshots`.
 */
final readonly class SyncDealQuoteSnapshotAction
{
    public function __construct(
        private DealRepository $deals,
    ) {}

    #[\NoDiscard]
    public function execute(SyncDealQuoteSnapshotInput $input, OperationContext $ctx): SyncDealQuoteSnapshotOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Syncing deal quote snapshot requires an active company scope.',
        );

        $snapshot = new DealQuoteSnapshot(
            id: UuidV7::generate(),
            companyId: $companyId,
            dealId: $input->dealId,
            commerceQuoteId: $input->commerceQuoteId,
            quoteVersion: $input->quoteVersion,
            totalNetMinor: $input->totalNetMinor,
            totalVatMinor: $input->totalVatMinor,
            totalGrossMinor: $input->totalGrossMinor,
            currency: $input->currency,
            snapshotJson: $input->snapshotJson,
            syncedAt: gmdate('Y-m-d\TH:i:s\Z'),
        );

        $saved = $this->deals->saveQuoteSnapshot([
            'id' => $snapshot->id,
            'company_id' => $snapshot->companyId,
            'deal_id' => $snapshot->dealId,
            'commerce_quote_id' => $snapshot->commerceQuoteId,
            'quote_version' => $snapshot->quoteVersion,
            'total_net_minor' => $snapshot->totalNetMinor,
            'total_vat_minor' => $snapshot->totalVatMinor,
            'total_gross_minor' => $snapshot->totalGrossMinor,
            'currency' => $snapshot->currency,
            'snapshot_json' => $snapshot->snapshotJson,
            'synced_at' => $snapshot->syncedAt,
        ]);

        return new SyncDealQuoteSnapshotOutput(
            snapshotId: (string) ($saved['id'] ?? $snapshot->id),
            dealId: $snapshot->dealId,
            commerceQuoteId: $snapshot->commerceQuoteId,
            quoteVersion: $snapshot->quoteVersion,
            totalGrossMinor: $snapshot->totalGrossMinor,
            currency: $snapshot->currency,
        );
    }
}
