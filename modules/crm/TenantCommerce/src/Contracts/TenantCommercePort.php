<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Contracts;

interface TenantCommercePort
{
    public function findStore(string $company, string $store, string $channel): ?array;
    public function findRecord(array $store, string $kind, string $id, bool $lock = false): ?array;
    public function listRecords(array $store, string $kind, ?string $after): array;
    public function writeCatalog(array $store, string $kind, string $operation, ?string $id, array $input): array;
    public function changeQuote(array $store, string $operation, ?array $quote, array $input): array;
    public function changeOrder(array $store, string $operation, array $order, array $input): array;
    public function linkQuote(array $store, string $kind, string $quote, string $deal, bool $primary = false): void;
    public function linkedDeal(array $store, string $kind, string $quote): ?string;
    public function lockConversion(array $store, string $quote): void;
    public function publish(string $event, string $kind, string $id, int $version, array $payload): void;
}
