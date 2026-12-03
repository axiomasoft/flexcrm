<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Wakeups\Ports;

use Illuminate\Database\ConnectionInterface;

interface RelationsSweepPort
{
    /** @return list<array{id: string, source_type: string, source_id: string, target_type: string, target_id: string}> */
    public function batch(ConnectionInterface $db, string $company, ?string $after): array;

    /**
     * @param list<array{entity_type: string, entity_id: string}> $references
     * @return array<string, bool> Existence by typed key. Unknown types have no result.
     */
    public function existsBatch(ConnectionInterface $db, string $company, array $references): array;

    /** @param non-empty-list<string> $relations */
    public function archive(ConnectionInterface $db, string $company, array $relations): void;

    public function cursor(ConnectionInterface $db, string $company): ?string;

    public function saveCursor(ConnectionInterface $db, string $company, ?string $cursor): void;
}
