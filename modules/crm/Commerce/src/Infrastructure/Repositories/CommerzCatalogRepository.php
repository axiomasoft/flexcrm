<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Repositories;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use Illuminate\Database\Query\Builder;

final readonly class CommerzCatalogRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function write(array $store, string $kind, string $operation, ?string $id, array $input): string
    {
        return match ($kind) {
            'products' => $this->writeProduct($store, $operation, $id, $input),
            'price-lists' => $this->writePriceList($store, $operation, $id, $input),
            default => throw CommerceProblems::invalid(),
        };
    }

    public function assertSellable(array $store, string $variant): void
    {
        if (!$this->table('variants as v')->join('commerce.cmz_listings as l', 'l.product_id', '=', 'v.product_id')
            ->where(['v.id' => $variant, 'l.channel_id' => $store['channel_id'], 'l.status' => 'published'])->exists()) {
            throw CommerceProblems::missing();
        }
    }

    public function readProduct(array $store, array $row): array
    {
        $row['handle'] = $this->localCode($store, $row['handle']);
        $row['name'] = json_decode($row['name'], true, flags: JSON_THROW_ON_ERROR);
        $row['description'] = $row['description'] === null ? null : json_decode($row['description'], true, flags: JSON_THROW_ON_ERROR);
        $row['variants'] = $this->table('variants')->where('product_id', $row['id'])->orderBy('id')->limit(100)
            ->get(['id', 'sku', 'status'])->map(fn ($variant): array => [
                'id' => $variant->id, 'sku' => $this->localCode($store, $variant->sku), 'status' => $variant->status, 'unit' => 'pcs',
            ])->all();
        $row['category_path'] = [];

        return $row;
    }

    public function localCode(array $store, string $code): string
    {
        $prefix = $store['channel_id'].'-';

        return str_starts_with($code, $prefix) ? substr($code, strlen($prefix)) : $code;
    }

    private function writeProduct(array $store, string $operation, ?string $id, array $input): string
    {
        $db = $this->database->connection();
        $values = ['updated_at' => $db->raw('pg_catalog.statement_timestamp()')];
        if (isset($input['name'])) {
            $values['name'] = json_encode([$store['default_locale'] => $input['name']], JSON_THROW_ON_ERROR);
        }
        if (array_key_exists('description', $input)) {
            $values['description'] = $input['description'] === null ? null
                : json_encode([$store['default_locale'] => $input['description']], JSON_THROW_ON_ERROR);
        }
        if (isset($input['handle'])) {
            $values['handle'] = $store['channel_id'].'-'.$input['handle'];
        }
        if ($id === null) {
            $id = UuidV7::generate();
            $type = UuidV7::generate();
            $timestamps = ['created_at' => $values['updated_at'], 'updated_at' => $values['updated_at']];
            $this->table('product_types')->insert(['id' => $type, 'code' => $type, 'name' => $values['name'],
                'kind' => $input['product_kind'] ?? 'service'] + $timestamps);
            $this->table('products')->insert($values + ['id' => $id, 'product_type_id' => $type, 'created_at' => $values['updated_at']]);
            $this->table('listings')->insert(['product_id' => $id, 'channel_id' => $store['channel_id'],
                'status' => 'published'] + $timestamps);
            $this->table('variants')->insert(['id' => UuidV7::generate(), 'product_id' => $id,
                'sku' => $store['channel_id'].'-'.($input['sku'] ?? $id)] + $timestamps);

            return $id;
        }
        $this->assertExclusiveChannel('listings', 'product_id', $id, $store);
        if ($operation === 'delete') {
            $values['status'] = 'archived';
            $this->table('listings')->where(['product_id' => $id, 'channel_id' => $store['channel_id']])
                ->update(['status' => 'unpublished', 'updated_at' => $values['updated_at']]);
        }
        $this->table('products')->where('id', $id)->update($values);

        return $id;
    }

    private function writePriceList(array $store, string $operation, ?string $id, array $input): string
    {
        $db = $this->database->connection();
        $time = $db->raw('pg_catalog.statement_timestamp()');
        $values = array_intersect_key($input, array_flip(['name', 'priority', 'currency']));
        $values['updated_at'] = $time;
        if (isset($input['code'])) {
            $values['code'] = $store['channel_id'].'-'.$input['code'];
        }
        if ($id === null) {
            $id = UuidV7::generate();
            $this->table('price_lists')->insert($values + ['id' => $id, 'currency' => $store['default_currency'], 'created_at' => $time]);
            $this->table('price_list_channels')->insert(['price_list_id' => $id, 'channel_id' => $store['channel_id']]);
        } else {
            $this->assertExclusiveChannel('price_list_channels', 'price_list_id', $id, $store);
            $this->table('price_lists')->where('id', $id)->update(
                $operation === 'delete' ? ['status' => 'archived', 'updated_at' => $time] : $values,
            );
        }
        foreach ($input['prices'] ?? [] as $price) {
            $this->assertSellable($store, $price['variant_id']);
            $this->table('prices')->insert([
                'id' => UuidV7::generate(), 'price_list_id' => $id, 'sellable_ref' => 'variant:'.$price['variant_id'],
                'amount_minor' => ZeroFloatAssertion::parseMinorUnitsInt($price['amount_minor']),
                'currency' => $this->table('price_lists')->where('id', $id)->value('currency'),
                'created_at' => $time, 'updated_at' => $time,
            ]);
        }

        return $id;
    }

    private function assertExclusiveChannel(string $table, string $column, string $id, array $store): void
    {
        if ($this->table($table)->where($column, $id)->where('channel_id', '<>', $store['channel_id'])->exists()) {
            throw CommerceProblems::conflict();
        }
    }

    private function table(string $logical): Builder
    {
        return $this->database->connection()->table('commerce.cmz_'.$logical)->useWritePdo();
    }
}
