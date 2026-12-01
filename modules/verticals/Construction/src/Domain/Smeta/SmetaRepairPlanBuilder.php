<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Smeta;

use InvalidArgumentException;

final class SmetaRepairPlanBuilder
{
    /** Build from verified findings with server-owned cell coordinates and corrections. */
    public function build(string $estimateId, string $workbookId, string $revision, array $corrections): array
    {
        if ($estimateId === '' || $workbookId === '' || $revision === '' || $corrections === []
            || !array_is_list($corrections) || count($corrections) > 64) {
            throw new InvalidArgumentException('Invalid repair plan.');
        }
        $operations = [];
        foreach ($corrections as $correction) {
            $operation = match ($correction['kind'] ?? null) {
                'set_range_values' => ['kind', 'sheet_id', 'row', 'column', 'cells'],
                'insert_row_before', 'delete_row' => ['kind', 'sheet_id', 'row', 'count'],
                default => throw new InvalidArgumentException('Unsupported repair operation.'),
            };
            $projected = array_intersect_key($correction, array_flip($operation));
            if (count($projected) !== count($operation)) {
                throw new InvalidArgumentException('Incomplete repair operation.');
            }
            $operations[] = $projected;
        }
        return [
            'estimate_id' => $estimateId, 'workbook_id' => $workbookId,
            'base_revision' => $revision, 'operations' => $operations,
        ];
    }
}
