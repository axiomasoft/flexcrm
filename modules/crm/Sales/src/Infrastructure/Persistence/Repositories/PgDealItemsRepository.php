<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Application\Deal\Ports\DealItemsRepository;
use FlexCrm\Modules\Sales\Contracts\DealTotalsDto;
use FlexCrm\Modules\Sales\Domain\Deal\SyncedQuote;
use Illuminate\Database\Query\Builder;
use LogicException;

final readonly class PgDealItemsRepository implements DealItemsRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function syncedQuote(string $dealId): ?array
    {
        $row = $this->quotes($dealId)->where('is_synced', true)->first();

        return $row === null ? null : (array) $row;
    }

    public function syncQuote(string $dealId, SyncedQuote $quote): void
    {
        $db = $this->database->connection();
        $db->table('crm.crm_deal_quotes')->upsert([[
            'company_id' => $this->company(), 'deal_id' => $dealId, 'commerz_quote_id' => $quote->id,
            'quote_kind' => $quote->kind, 'quote_status' => $quote->status, 'quote_number' => $quote->number,
            'quote_version' => $quote->version, 'currency' => $quote->currency, 'total_minor' => $quote->totalMinor,
            'valid_until' => $quote->validUntil, 'is_synced' => true, 'last_synced_at' => $db->raw('pg_catalog.clock_timestamp()'),
        ]], ['company_id', 'deal_id', 'quote_kind', 'commerz_quote_id'],
            ['quote_status', 'quote_number', 'quote_version', 'currency', 'total_minor', 'valid_until', 'is_synced', 'last_synced_at']);
    }

    public function replace(string $dealId, DealTotalsDto $totals, string $discountType, int $bps, int $baseMinor, ?string $quoteId): void
    {
        $db = $this->database->connection();
        $company = $this->company();
        $items = $db->table('crm.crm_deal_items');
        $items->where('company_id', $company)->where('deal_id', $dealId)->delete();
        $data = array_map(static fn (array $line): array => [
            'company_id' => $company, 'deal_id' => $dealId, 'source' => $quoteId === null ? 'manual' : 'commerz_quote',
        ] + $line, $totals->lines);
        foreach (array_chunk($data, 100) as $chunk) {
            $db->table('crm.crm_deal_items')->insert($chunk);
        }
        $fields = [
            'amount_mode' => $quoteId === null ? 'items' : 'synced_quote',
            'primary_quote_id' => $quoteId,
            'subtotal_minor' => $totals->subtotalMinor,
            'doc_discount_type' => $discountType, 'doc_discount_bps' => $bps, 'doc_discount_minor' => $totals->docDiscountMinor,
            'discount_total_minor' => $totals->discountTotalMinor, 'tax_total_minor' => $totals->taxTotalMinor,
            'amount_minor' => $totals->amountMinor, 'amount_base_minor' => $baseMinor,
        ];
        if ($quoteId !== null) {
            $fields['fx_snapshot_locked'] = true;
        }
        $this->updateDeal($dealId, $fields);
    }

    public function matches(string $dealId, DealTotalsDto $totals, string $discountType, int $bps): bool
    {
        $db = $this->database->connection();
        $scope = ['company_id' => $this->company(), 'deal_id' => $dealId];
        $rows = $db->table('crm.crm_deal_items')->useWritePdo()->where($scope)->get()->keyBy('quote_line_key');
        if ($rows->count() !== count($totals->lines)) {
            return false;
        }
        foreach ($totals->lines as $line) {
            $stored = $rows->get($line['quote_line_key']);
            foreach ($line as $field => $value) {
                $actual = $stored->{$field} ?? null;
                if (($actual === null) !== ($value === null) || (string) $actual !== (string) $value) {
                    return false;
                }
            }
        }

        return $db->table('crm.crm_deals')->useWritePdo()
            ->where('company_id', $scope['company_id'])->where('id', $dealId)
            ->where('doc_discount_type', $discountType)->where('doc_discount_bps', $bps)
            ->where('doc_discount_minor', $totals->docDiscountMinor)->exists();
    }

    public function linkOrder(string $dealId, string $orderId): void
    {
        $this->updateDeal($dealId, ['commerz_order_id' => $orderId, 'fx_snapshot_locked' => true]);
    }

    /** @param array<string, mixed> $fields */
    private function updateDeal(string $dealId, array $fields): void
    {
        $db = $this->database->connection();
        if ($db->table('crm.crm_deals')->where('company_id', $this->company())->where('id', $dealId)->update($fields + [
            'version' => $db->raw('version + 1'), 'updated_at' => $db->raw('pg_catalog.clock_timestamp()'),
        ]) !== 1) {
            throw new LogicException('The locked deal could not be updated.');
        }
    }

    private function quotes(string $dealId): Builder
    {
        return $this->database->connection()->table('crm.crm_deal_quotes')->useWritePdo()
            ->where('company_id', $this->company())->where('deal_id', $dealId);
    }

    private function company(): string
    {
        return $this->database->scope()->scopeId ?? throw new LogicException('A deal requires a company scope.');
    }
}
