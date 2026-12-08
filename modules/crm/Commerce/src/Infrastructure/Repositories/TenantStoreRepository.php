<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Repositories;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Commerce\Contracts\CommerceGateway;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use Illuminate\Database\Query\Builder;

final readonly class TenantStoreRepository implements CommerceGateway
{
    public function __construct(
        private ScopedDatabasePort $database,
        private CommerzCatalogRepository $catalog,
        private CommerzQuoteRepository $quotes,
        private CommerzOrderRepository $orders,
        private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true),
    ) {}

    public function findStore(string $company, string $store, string $channel): ?array
    {
        $scope = $this->database->scope();
        if ($scope->scopeId !== $company || !in_array($company, $scope->visibleScopeIds, true)) {
            throw CommerceProblems::denied();
        }
        $row = $this->database->connection()->table('commerce.tcom_company_stores as s')->useWritePdo()
            ->join('commerce.cmz_channels as c', static function ($join): void {
                $join->on('c.id', 's.channel_id')->on('c.store_id', 's.store_id');
            })->join('commerce.cmz_stores as vendor_store', 'vendor_store.id', '=', 's.store_id')
            ->where(['s.company_id' => $company, 's.store_id' => $store, 's.channel_id' => $channel, 's.is_active' => true,
                'c.status' => 'active', 'vendor_store.status' => 'active'])
            ->first(['s.company_id', 's.store_id', 's.channel_id', 's.org_path', 's.default_currency', 'c.default_locale']);

        if ($row === null) {
            return null;
        }
        // Commerz discovers its schema fingerprint with current_schema().
        $this->database->connection()->statement('SET LOCAL search_path = commerce, org, access, crm, tasks, office_ops, integration, ext, pg_temp');

        return (array) $row + ['actor_id' => $scope->actorId];
    }

    public function findRecord(array $store, string $kind, string $id, bool $lock = false): ?array
    {
        $query = $this->records($store, $kind)->where('r.id', $id);
        if ($lock) {
            $query->lock('FOR UPDATE OF r NOWAIT');
        }
        $row = $query->first();

        return $row === null ? null : $this->readRecord($store, $kind, (array) $row);
    }

    public function listRecords(array $store, string $kind, ?string $after): array
    {
        return $this->records($store, $kind)->when($after !== null, static fn (Builder $q) => $q->where('r.id', '>', $after))
            ->orderBy('r.id')->limit(100)->get()->map(fn ($row): array => $this->readRecord($store, $kind, (array) $row))->all();
    }

    public function writeCatalog(array $store, string $kind, string $operation, ?string $id, array $input): array
    {
        $id = $this->catalog->write($store, $kind, $operation, $id, $input);

        return $this->findRecord($store, $kind, $id) ?? throw CommerceProblems::missing();
    }

    public function changeQuote(array $store, string $operation, ?array $quote, array $input): array
    {
        [$kind, $id] = $this->quotes->change($store, $operation, $quote, $input);

        return $this->findRecord($store, $kind, $id) ?? throw CommerceProblems::missing();
    }

    public function changeOrder(array $store, string $operation, array $order, array $input): array
    {
        $this->orders->change($store, $operation, $order, $input);

        return $this->findRecord($store, 'orders', $order['id']) ?? throw CommerceProblems::missing();
    }

    public function linkQuote(array $store, string $kind, string $quote, string $deal, bool $primary = false): void
    {
        $table = $this->database->connection()->table('commerce.tcom_deal_quote_links')->useWritePdo();
        $dealKey = ['company_id' => $store['company_id'], 'deal_id' => $deal];
        $quoteKey = ['quote_kind' => $kind, 'commerz_quote_id' => $quote];
        $table->insertOrIgnore($dealKey + $quoteKey);
        if ($this->linkedDeal($store, $kind, $quote) !== $deal) {
            throw CommerceProblems::conflict();
        }
        if ($primary) {
            (clone $table)->where($dealKey)->where('is_primary', true)->update(['is_primary' => false]);
            $table->where($dealKey + $quoteKey)->update(['is_primary' => true]);
        }
    }

    public function linkedDeal(array $store, string $kind, string $quote): ?string
    {
        return $this->database->connection()->table('commerce.tcom_deal_quote_links')->useWritePdo()->where([
            'company_id' => $store['company_id'], 'quote_kind' => $kind, 'commerz_quote_id' => $quote,
        ])->value('deal_id');
    }

    public function lockConversion(array $store, string $quote): void
    {
        if ($this->database->connection()->scalar(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ['commerce:convert:'.$store['company_id'].':'.$quote], false,
        ) !== true) {
            throw CommerceProblems::fromCode('command_in_progress', 409);
        }
    }

    public function publish(string $event, string $kind, string $id, int $version, array $payload): void
    {
        $scope = $this->database->scope();
        $company = $scope->scopeId ?? throw CommerceProblems::denied();
        $envelope = $this->outbox->buildEnvelope(
            eventId: UuidV7::generate(), eventType: $event, producerCell: 'crm',
            routingScope: 'intra_account', accountId: $scope->accountId, scopeId: $company,
            originScopeType: 'company', originScopeId: $company, actorType: 'human',
            actorId: $scope->actorId, activeRoleId: $scope->activeRoleId, orderingKey: 'commerce:'.$kind.':'.$id,
            orderingSeq: $version, revision: $version, traceparent: null,
            payload: ['entity_type' => $kind, 'entity_id' => $id, 'company_id' => $company] + $payload,
        );
        if ($this->outbox->write($this->database->connection(), $envelope)->eventId !== $envelope->eventId) {
            throw CommerceProblems::fromCode('commerce_outbox_unavailable', 503);
        }
    }

    private function records(array $store, string $kind): Builder
    {
        $db = $this->database->connection();
        [$table, $link, $key] = match ($kind) {
            'products', 'storefront' => ['products', 'listings', 'product_id'],
            'price-lists' => ['price_lists', 'price_list_channels', 'price_list_id'],
            'shipping' => ['shipping_methods', 'shipping_method_channels', 'shipping_method_id'],
            'promotions' => ['promotions', 'promotion_channels', 'promotion_id'],
            'quote_request' => ['b2b_quote_requests', null, null],
            'negotiated_quote' => ['b2b_negotiated_quotes', null, null],
            'staged_quote' => ['b2b_staged_quotes', null, null],
            'orders' => ['orders', null, null],
            'inventory' => ['stock_reservations', null, null],
            'subscriptions' => ['subscription_contracts', null, null],
            default => throw CommerceProblems::missing(),
        };
        $query = $db->table('commerce.cmz_'.$table.' as r')->useWritePdo()->select('r.*');
        if ($kind === 'staged_quote') {
            $query->join('commerce.cmz_b2b_quote_requests as q', 'q.id', '=', 'r.quote_request_id')
                ->where('q.channel_id', $store['channel_id']);
        } elseif ($link !== null) {
            $query->join('commerce.cmz_'.$link.' as l', 'l.'.$key, '=', 'r.id')->where('l.channel_id', $store['channel_id']);
        } else {
            $query->where('r.channel_id', $store['channel_id']);
        }
        if ($kind === 'orders') {
            $query->where('r.store_id', $store['store_id'])->selectSub(
                $db->table('commerce.cmz_order_events as e')->select('e.created_at')->whereColumn('e.order_id', 'r.id')
                    ->where('e.type', 'payment_state_changed')->where('e.data->to', 'paid')->orderBy('e.id')->limit(1),
                'paid_at',
            );
        }
        if ($kind === 'storefront') {
            $query->where(['l.status' => 'published', 'r.status' => 'active'])
                ->whereRaw('(l.available_from IS NULL OR l.available_from <= pg_catalog.statement_timestamp())')
                ->whereRaw('(l.available_until IS NULL OR l.available_until > pg_catalog.statement_timestamp())');
        }

        return $query;
    }

    private function readRecord(array $store, string $kind, array $row): array
    {
        if (in_array($kind, ['products', 'storefront'], true)) {
            $row = $this->catalog->readProduct($store, $row);
        }
        if ($kind === 'price-lists') {
            $row['code'] = $this->catalog->localCode($store, $row['code']);
        }

        return ['kind' => $kind, 'store_id' => $store['store_id'], 'channel_id' => $store['channel_id']] + $row;
    }
}
