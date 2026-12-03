<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Projection;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use stdClass;

final class SparseWorkbookLimits
{
    public const int MAX_POPULATED_CELLS = 250_000;
    public const int MAX_ROW_IDX = 1_000_000;
    public const int MAX_COL_IDX = 16_384;
    public const int MAX_CELL_CHARS = 32_768;

    public static function check(stdClass $workbook): void
    {
        $sheets = $workbook->native->sheets ?? null;
        if (!$sheets instanceof stdClass) {
            throw SpreadsheetsProblems::fromCode('unsupported_content', 422);
        }

        $count = 0;
        foreach (get_object_vars($sheets) as $sheet) {
            // Univer stores zero-based coordinates as object keys, including sparse far-away cells.
            foreach (self::entries($sheet->cellData ?? null) as $row => $cells) {
                self::checkIndex((string) $row, self::MAX_ROW_IDX);
                foreach (self::entries($cells) as $column => $cell) {
                    self::checkIndex((string) $column, self::MAX_COL_IDX);
                    if (++$count > self::MAX_POPULATED_CELLS) {
                        throw self::tooLarge('max_populated_cells');
                    }
                    if (!$cell instanceof stdClass) {
                        throw SpreadsheetsProblems::fromCode('unsupported_content', 422);
                    }
                    foreach (['v', 'f'] as $field) {
                        self::checkText($cell->{$field} ?? null);
                    }
                    if (($cell->p ?? null) instanceof stdClass && ($cell->p->body ?? null) instanceof stdClass) {
                        self::checkText($cell->p->body->dataStream ?? null);
                    }
                }
            }
        }
    }

    private static function checkIndex(string $index, int $exclusiveMax): void
    {
        if (preg_match('/\A(?:0|[1-9][0-9]{0,6})\z/', $index) !== 1 || (int) $index >= $exclusiveMax) {
            throw self::tooLarge('cell_coordinate');
        }
    }

    public static function checkText(mixed $value): void
    {
        if (is_string($value) && strlen($value) > self::MAX_CELL_CHARS
            && mb_strlen($value, 'UTF-8') > self::MAX_CELL_CHARS) {
            throw self::tooLarge('max_cell_chars');
        }
    }

    /** @return iterable<int|string, mixed> */
    private static function entries(mixed $value): iterable
    {
        if ($value instanceof stdClass) {
            yield from get_object_vars($value);
        } elseif ($value !== null) {
            throw SpreadsheetsProblems::fromCode('unsupported_content', 422);
        }
    }

    private static function tooLarge(string $reason): DomainProblem
    {
        return SpreadsheetsProblems::fromCode('limit_exceeded', 413, ['reason' => $reason]);
    }
}
