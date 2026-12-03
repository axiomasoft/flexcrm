<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Wakeups\Actions;

use FlexCrm\Modules\Sales\Application\Wakeups\Ports\RelationsSweepPort;
use Illuminate\Database\ConnectionInterface;

final readonly class SweepRelationsAction
{
    public function __construct(private RelationsSweepPort $relations) {}

    /** @return ?string Cursor for the next page. */
    public function execute(ConnectionInterface $db, string $company, ?string $after): ?string
    {
        $saved = $this->relations->cursor($db, $company);
        $rows = $this->relations->batch($db, $company, $after ?? $saved);
        $refs = [];
        foreach ($rows as $row) {
            foreach (['source', 'target'] as $side) {
                $type = $row[$side.'_type'];
                $id = $row[$side.'_id'];
                $refs[$type.':'.$id] = ['entity_type' => $type, 'entity_id' => $id];
            }
        }

        $exists = [];
        foreach (array_chunk($refs, 500) as $chunk) {
            $exists += $this->relations->existsBatch($db, $company, $chunk);
        }
        $orphans = [];
        foreach ($rows as $row) {
            if (($exists[$row['source_type'].':'.$row['source_id']] ?? null) === false
                || ($exists[$row['target_type'].':'.$row['target_id']] ?? null) === false) {
                $orphans[] = $row['id'];
            }
        }

        if ($orphans !== []) {
            $this->relations->archive($db, $company, $orphans);
        }
        $next = count($rows) === 1000 ? $rows[999]['id'] : null;
        $this->relations->saveCursor($db, $company, $next);

        return $next;
    }
}
