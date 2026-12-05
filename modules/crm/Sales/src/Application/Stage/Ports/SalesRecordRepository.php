<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Stage\Ports;

use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;

interface SalesRecordRepository
{
    /** @return array<string, mixed> */
    public function find(SalesEntity $entity, string $id, bool $lock = false, bool $includeArchived = false): array;

    /** @return array<string, mixed> */
    public function findVisible(SalesEntity $entity, string $id): array;

    /**
     * One visibility read for a deal-list page. Keys are record ids.
     *
     * @param list<string> $ids
     * @return array<string, array<string, mixed>>
     */
    public function findVisibleByIds(SalesEntity $entity, array $ids): array;

    /** @return list<array<string, mixed>> */
    public function page(SalesEntity $entity, ?string $after): array;

    /** @return array<string, mixed> */
    public function stage(SalesEntity $entity, string $id): array;

    /** @return array<string, mixed> */
    public function initialStage(SalesEntity $entity, ?string $pipelineId): array;

    /** @param array<string, mixed> $from @param array<string, mixed> $to */
    public function isNextOpenStage(array $from, array $to): bool;

    public function assertReason(SalesEntity $entity, string $reasonId): void;

    /** @param array<string, mixed> $fields @return array<string, mixed> */
    public function insert(SalesEntity $entity, array $fields): array;

    /** @param array<string, mixed> $fields @return array<string, mixed> */
    public function change(SalesEntity $entity, string $id, array $fields, bool $archive = false): array;

    /** @param array<string, mixed> $fields @return array<string, mixed> */
    public function updateStage(SalesEntity $entity, string $id, array $fields): array;

    /** @param array<string, mixed>|null $previous @param array<string, mixed> $current */
    public function appendHistory(SalesEntity $entity, ?array $previous, array $current, string $kind, ?string $reason): void;
}
