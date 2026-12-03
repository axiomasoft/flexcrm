<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application;

use Closure;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandCalculator;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandInput;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandSpec;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandState;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetMarker;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\CanonicalJson;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use stdClass;

final readonly class CfSafeWorktreePatchService
{
    private const CF = 'SHEET_CONDITIONAL_FORMATTING_PLUGIN';
    private const SNAPSHOT_LIMIT = 33_554_432;
    private const MAX_ROWS = 1_048_576;

    public function __construct(private IdleTransaction $transactions) {}

    /**
     * Preview a Files-authorized base through the existing Vaulter candidate
     * calculator. A value edit carries the expected old and proposed new cell.
     */
    public function previewWorkbook(SheetTarget $target, SheetCommandState $base, array $operations,
        SheetCommandCalculator $calculator, CanonicalJson $json, ?Closure $shiftFormula = null): array
    {
        $this->transactions->assertIdle();
        if ($base->nodeId !== $target->nodeId() || !$base->isWorkbookContent || $base->pending) {
            throw SpreadsheetsProblems::fromCode('workbook_conflict', 409);
        }
        $snapshot = $calculator->snapshot($base);
        $revision = $base->marker->etag($base->nodeId);
        $id = bin2hex(random_bytes(16));
        $batchNumber = 0;

        return $this->preview($base->documentId, $revision, $snapshot, $operations,
            function (stdClass $workbook, array $batch) use ($target, $base, $calculator, $json, $revision, $id, &$batchNumber): array {
                $commands = $this->runtimeCommands($batch[0]);
                $changed = [];
                foreach (array_chunk($commands, 64) as $part) {
                    $digest = $json->sha256($workbook);
                    $marker = new SheetMarker($base->marker->generation, $base->marker->position, $digest);
                    $commandId = $id.'-'.++$batchNumber;
                    $input = new SheetCommandInput(
                        new SheetCommandSpec($commandId, 'exact_base', $marker->generation, $revision, $part),
                        [], false, $digest, $digest,
                    );
                    $result = $calculator->apply($target, $base, $workbook, $marker, $input, $commandId);
                    if ($result['changed_ranges'] === []) {
                        continue;
                    }
                    $candidate = new SheetCommandState(
                        $base->documentId, $base->nodeId, $base->type, $base->writeMode, $base->protocol,
                        false, $marker, true, $result['content'],
                    );
                    $workbook = $calculator->snapshot($candidate);
                    $changed = array_merge($changed, $result['changed_ranges']);
                }
                return ['workbook' => $workbook, 'changed_ranges' => $changed];
            }, $shiftFormula);
    }

    /** Translate zero-based worktree edits to the existing one-based Sheets protocol. */
    private function runtimeCommands(array $edit): array
    {
        $position = ['sheet_id' => $edit['sheet_id'], 'row' => $edit['row'] + 1];
        if (self::isStructural($edit)) {
            return [(object) ($position + ['kind' => $edit['kind'], 'count' => $edit['count']])];
        }
        $commands = [];
        $expected = [];
        $values = [];
        foreach ($edit['cells'] as $offset => $cell) {
            if (!is_array($cell) || count($cell) !== 2 || !array_key_exists('before', $cell) || !array_key_exists('after', $cell)) {
                throw SpreadsheetsProblems::fromCode('invalid_command', 422);
            }
            $before = $this->runtimeCell($cell['before']);
            $after = $this->runtimeCell($cell['after']);
            $column = $edit['column'] + 1 + $offset;
            if (isset($after->formula)) {
                $this->appendValueRun($commands, $position, $column, $expected, $values);
                $expected = $values = [];
                if (strlen($after->formula) > 512 || !preg_match(
                    '/\A=(?:(?:ROUND|SUM|MIN|MAX|ABS)\(|\$?[A-Z]{1,3}\$?[1-9][0-9]{0,6}|[0-9+*\/%.(),: -])+\z/i',
                    $after->formula,
                )) {
                    throw SpreadsheetsProblems::fromCode('unsupported_content', 422, ['reason' => 'unsafe_formula']);
                }
                $commands[] = (object) ($position + [
                    'kind' => 'set_formula', 'column' => $column, 'expected' => $before, 'formula' => $after->formula,
                ]);
                continue;
            }
            $expected[] = $before;
            $values[] = $after;
        }
        $this->appendValueRun($commands, $position, $edit['column'] + 1 + count($edit['cells']), $expected, $values);
        return $commands;
    }

    private function appendValueRun(array &$commands, array $position, int $nextColumn, array $expected, array $values): void
    {
        if ($values !== []) {
            $commands[] = (object) ($position + [
                'kind' => 'set_values', 'column' => $nextColumn - count($values), 'values' => [$values], 'expected' => [$expected],
            ]);
        }
    }

    private function runtimeCell(mixed $cell): ?stdClass
    {
        if ($cell === null) {
            return null;
        }
        if (!is_array($cell) || count($cell) !== 1) {
            throw SpreadsheetsProblems::fromCode('invalid_command', 422);
        }
        $field = array_key_first($cell);
        $valid = match ($field) {
            'formula', 'text' => is_string($cell[$field]),
            'number' => is_int($cell[$field]) && abs($cell[$field]) <= 9_007_199_254_740_991,
            'boolean' => is_bool($cell[$field]),
            default => false,
        };
        if (!$valid) {
            throw SpreadsheetsProblems::fromCode('invalid_command', 422);
        }
        return (object) $cell;
    }

    /**
     * The calculator operates only on a detached snapshot and returns the new
     * snapshot and changed ranges. The saved document is outside this service.
     *
     * @param list<array> $operations
     * @param Closure(stdClass, list<array>): array{workbook: stdClass, changed_ranges: array} $calculate
     * @param null|Closure(stdClass, string, array): stdClass $shiftFormula
     */
    public function preview(string $workbookId, string $revision, stdClass $snapshot, array $operations,
        Closure $calculate, ?Closure $shiftFormula = null): array
    {
        $this->transactions->assertIdle();
        if ($workbookId === '' || $revision === '' || !array_is_list($operations) || $operations === [] || count($operations) > 64) {
            throw SpreadsheetsProblems::fromCode('invalid_command', 422);
        }
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $this->checkSize($encoded);
        $workbook = json_decode($encoded, flags: JSON_THROW_ON_ERROR);
        if (!($workbook->native ?? null) instanceof stdClass || !is_array($workbook->native->resources ?? null)) {
            throw SpreadsheetsProblems::fromCode('unsupported_content', 422);
        }

        $commands = $this->commands($operations);
        $structural = array_values(array_filter($operations, self::isStructural(...)));
        $formatting = $structural === [] ? null : $this->detachFormatting($workbook, $structural, $shiftFormula);
        $changes = [];
        foreach ($commands as $batch) {
            $result = $calculate($workbook, $batch);
            $workbook = $result['workbook'];
            $changes = array_merge($changes, $result['changed_ranges']);
            $this->checkSize(json_encode($workbook, JSON_THROW_ON_ERROR));
        }
        if ($formatting !== null) {
            $workbook->native->resources = array_values(array_filter($workbook->native->resources,
                static fn (stdClass $resource): bool => $resource->name !== self::CF));
            $workbook->native->resources[] = $formatting;
        }
        $candidate = json_encode($workbook, JSON_THROW_ON_ERROR);
        $this->checkSize($candidate);
        $baseDigest = hash('sha256', $encoded);

        return [
            'workbook_id' => $workbookId, 'base_revision' => $revision, 'base_sha256' => $baseDigest,
            'preview_sha256' => hash('sha256', json_encode([$workbookId, $revision, $baseDigest, $workbook], JSON_THROW_ON_ERROR)),
            'mode' => $structural === [] ? 'value_only_safe' : 'cf_safe_worktree',
            'requires_hitl_approval' => true, 'changed_ranges' => $changes, 'workbook' => $workbook,
        ];
    }

    private function commands(array $operations): array
    {
        $batches = [];
        $total = 0;
        foreach ($operations as $operation) {
            if (!is_array($operation) || !is_string($operation['sheet_id'] ?? null) || $operation['sheet_id'] === '' || !is_int($operation['row'] ?? null)
                || $operation['row'] < 0 || $operation['row'] >= self::MAX_ROWS) {
                throw SpreadsheetsProblems::fromCode('invalid_command', 422);
            }
            if (self::isStructural($operation)) {
                if (!is_int($operation['count'] ?? null) || $operation['count'] < 1 || $operation['count'] > 10_000
                    || $operation['row'] + $operation['count'] > self::MAX_ROWS) {
                    throw SpreadsheetsProblems::fromCode('invalid_command', 422);
                }
                $batches[] = [array_intersect_key($operation, array_flip(['kind', 'sheet_id', 'row', 'count']))];
                continue;
            }
            $cells = $operation['cells'] ?? null;
            if (($operation['kind'] ?? null) !== 'set_range_values' || !is_array($cells) || !array_is_list($cells)
                || $cells === [] || !is_int($operation['column'] ?? null) || $operation['column'] < 0
                || count($cells) > 16_384 - $operation['column']) {
                throw SpreadsheetsProblems::fromCode('invalid_command', 422);
            }
            $total += count($cells);
            if ($total > 10_000) {
                throw SpreadsheetsProblems::fromCode('limit_exceeded', 413);
            }
            foreach (array_chunk($cells, 2500) as $index => $chunk) {
                $batches[] = [[
                    'kind' => 'set_range_values', 'sheet_id' => $operation['sheet_id'],
                    'row' => $operation['row'], 'column' => $operation['column'] + 2500 * $index, 'cells' => $chunk,
                ]];
            }
        }
        return $batches;
    }

    private function detachFormatting(stdClass $workbook, array $commands, ?Closure $shiftFormula): ?stdClass
    {
        $formatting = null;
        foreach ($workbook->native->resources as $index => $resource) {
            if (($resource->name ?? null) !== self::CF) {
                continue;
            }
            if ($formatting !== null || !is_string($resource->data ?? null)) {
                throw SpreadsheetsProblems::fromCode('unsupported_content', 422);
            }
            $rules = json_decode($resource->data === '' ? '{}' : $resource->data, flags: JSON_THROW_ON_ERROR);
            if (!$rules instanceof stdClass) {
                throw SpreadsheetsProblems::fromCode('unsupported_content', 422);
            }
            foreach ($commands as $command) {
                foreach ($rules as $sheetId => $sheetRules) {
                    if (!is_array($sheetRules)) {
                        throw SpreadsheetsProblems::fromCode('unsupported_content', 422);
                    }
                    $shifted = [];
                    foreach ($sheetRules as $rule) {
                        if (!is_array($rule->ranges ?? null) || !($rule->rule ?? null) instanceof stdClass) {
                            throw SpreadsheetsProblems::fromCode('unsupported_content', 422);
                        }
                        if (($rule->rule->type ?? null) === 'formula' || isset($rule->rule->formula)
                            || (is_string($rule->rule->value ?? null) && str_starts_with($rule->rule->value, '='))) {
                            if ($shiftFormula === null) {
                                throw SpreadsheetsProblems::fromCode('CF_SHIFT_GATE_CUSTOM_FORMULA', 409);
                            }
                            $rule = $shiftFormula($rule, (string) $sheetId, $command);
                        }
                        if ((string) $sheetId === $command['sheet_id']) {
                            $rule->ranges = array_values(array_filter(array_map(
                                fn (stdClass $range): ?stdClass => $this->shiftRange($range, $command), $rule->ranges,
                            )));
                        }
                        if ($rule->ranges !== []) {
                            $shifted[] = $rule;
                        }
                    }
                    $rules->{$sheetId} = $shifted;
                }
            }
            $resource->data = json_encode($rules, JSON_THROW_ON_ERROR);
            $formatting = $resource;
            unset($workbook->native->resources[$index]);
        }
        $workbook->native->resources = array_values($workbook->native->resources);
        return $formatting;
    }

    private function shiftRange(stdClass $range, array $command): ?stdClass
    {
        $start = $range->startRow ?? null;
        $end = $range->endRow ?? null;
        if (!is_int($start) || !is_int($end) || $start < 0 || $end < $start || $end >= self::MAX_ROWS) {
            throw SpreadsheetsProblems::fromCode('unsupported_content', 422);
        }
        $row = $command['row'];
        $count = $command['count'];
        if ($command['kind'] === 'insert_row_before') {
            $range->startRow = $start < $row ? $start : $start + $count;
            $range->endRow = $end < $row ? $end : $end + $count;
            if ($range->endRow >= self::MAX_ROWS) {
                throw SpreadsheetsProblems::fromCode('limit_exceeded', 413);
            }
            return $range;
        }
        $after = $row + $count;
        if ($start >= $row && $end < $after) {
            return null;
        }
        $range->startRow = $start < $row ? $start : max($row, $start - $count);
        $range->endRow = $end < $row ? $end : max($row - 1, $end - $count);
        return $range;
    }

    private static function isStructural(array $operation): bool
    {
        return in_array($operation['kind'] ?? null, ['insert_row_before', 'delete_row'], true);
    }

    private function checkSize(string $snapshot): void
    {
        if (strlen($snapshot) > self::SNAPSHOT_LIMIT) {
            throw SpreadsheetsProblems::fromCode('limit_exceeded', 413);
        }
    }
}
