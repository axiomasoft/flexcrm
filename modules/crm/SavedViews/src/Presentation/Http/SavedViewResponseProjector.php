<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Presentation\Http;

use FlexCrm\Modules\SavedViews\Application\Queries\ExecuteSavedViewOutput;

/**
 * Projects `ExecuteSavedViewOutput` to HTTP / MCP JSON payloads, appending `_fls_masked_fields`
 * whenever shared view sanitization masked or redacted fields (`ADR-N19`).
 */
final readonly class SavedViewResponseProjector
{
    /**
     * @return array{
     *   view_id: string,
     *   entity_type: string,
     *   view_type: string,
     *   rows: list<array<string, string|int|bool|null>>,
     *   next_cursor: ?string,
     *   _fls_masked_fields: list<string>
     * }
     */
    #[\NoDiscard]
    public function projectExecution(ExecuteSavedViewOutput $output): array
    {
        $maskedLookup = array_fill_keys($output->maskedFields, true);
        $hiddenLookup = array_fill_keys($output->strippedHiddenFields, true);

        $projectedRows = [];
        foreach ($output->rows as $row) {
            $cleanRow = [];
            foreach ($row as $field => $value) {
                if (isset($hiddenLookup[$field])) {
                    continue;
                }
                if (isset($maskedLookup[$field])) {
                    $cleanRow[$field] = '***';

                    continue;
                }
                $cleanRow[$field] = $value;
            }
            $projectedRows[] = $cleanRow;
        }

        return [
            'view_id' => $output->viewId,
            'entity_type' => $output->entityType,
            'view_type' => $output->viewType,
            'rows' => $projectedRows,
            'next_cursor' => $output->nextCursor,
            '_fls_masked_fields' => $output->maskedFields,
        ];
    }
}
