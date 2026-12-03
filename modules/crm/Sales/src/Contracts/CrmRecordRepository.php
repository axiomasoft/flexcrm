<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

interface CrmRecordRepository
{
    /** @param array<string, mixed> $fields @return array<string, mixed> */
    public function create(RecordType $type, string $company, array $fields): array;

    /** @return array<string, mixed>|null */
    public function find(RecordType $type, string $id, bool $lock = false, bool $includeArchived = false): ?array;

    /** @param array<string, mixed> $fields @return array<string, mixed> */
    public function change(RecordType $type, string $company, string $id, array $fields): array;

    public function hasOpenDeals(string $company, string $counterpartyId): bool;

    /** @return list<array<string, mixed>> */
    public function page(RecordType $type, ?string $after, ?string $parent = null): array;
}
