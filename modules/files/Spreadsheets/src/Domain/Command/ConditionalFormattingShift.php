<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Command;

use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use JsonException;
use stdClass;

final class ConditionalFormattingShift
{
    private const string RESOURCE = 'SHEET_CONDITIONAL_FORMATTING_PLUGIN';

    /** @param list<stdClass> $commands */
    public function prepare(stdClass $workbook, array $commands, bool $detach): stdClass
    {
        if (!array_any($commands, static fn (stdClass $command): bool => in_array($command->kind ?? null, [
            'insert_row_before', 'delete_row', 'insert_column_before', 'delete_column', 'rename_sheet',
        ], true))) {
            return $workbook;
        }
        foreach ($workbook->native->resources ?? [] as $index => $resource) {
            if (($resource->name ?? null) !== self::RESOURCE) {
                continue;
            }

            return $this->prepareResource($workbook, $index, $resource, $detach);
        }

        return $workbook;
    }

    private static function range(mixed $value): stdClass
    {
        if (!$value instanceof stdClass) {
            throw SpreadsheetsProblems::fromCode('unsupported_content', 422, ['reason' => 'invalid_conditional_formatting']);
        }
        $rectangle = new stdClass();
        foreach (['startRow', 'endRow', 'startColumn', 'endColumn'] as $coordinate) {
            if (!is_int($value->{$coordinate} ?? null)) {
                throw SpreadsheetsProblems::fromCode('unsupported_content', 422, ['reason' => 'invalid_conditional_formatting']);
            }
            $rectangle->{$coordinate} = $value->{$coordinate};
        }
        if (is_int($value->rangeType ?? null)) {
            $rectangle->rangeType = $value->rangeType;
        }

        return $rectangle;
    }

    private function prepareResource(stdClass $workbook, int $index, stdClass $resource, bool $detach): stdClass
    {
        if (($resource->data ?? null) === '') {
            return $workbook;
        }
        try {
            $map = is_string($resource->data ?? null) ? json_decode($resource->data, flags: JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            throw SpreadsheetsProblems::fromCode('unsupported_content', 422, ['reason' => 'invalid_conditional_formatting']);
        }
        if (!$map instanceof stdClass) {
            throw SpreadsheetsProblems::fromCode('unsupported_content', 422, ['reason' => 'invalid_conditional_formatting']);
        }
        $conflicts = [];
        foreach (get_object_vars($map) as $sheet => $rules) {
            if (!is_array($rules)) {
                throw SpreadsheetsProblems::fromCode('unsupported_content', 422, ['reason' => 'invalid_conditional_formatting']);
            }
            $retained = [];
            foreach ($rules as $rule) {
                $value = $rule->rule->value ?? null;
                $formula = $rule->rule->formula ?? (is_string($value) && str_starts_with($value, '=') ? $value : null);
                if (($rule->rule->type ?? null) !== 'formula' && !is_string($formula)) {
                    $retained[] = $rule;
                    continue;
                }
                // Upstream refuses custom formulas across the workbook because a formula can refer to another sheet.
                if (!is_string($rule->cfId ?? null) || !is_array($rule->ranges ?? null) || !is_string($formula)) {
                    throw SpreadsheetsProblems::fromCode('unsupported_content', 422, ['reason' => 'invalid_conditional_formatting']);
                }
                $ranges = array_map(self::range(...), $rule->ranges);
                $conflicts[] = ['cfId' => $rule->cfId, 'ranges' => $ranges, 'formula' => $formula];
            }
            $map->{$sheet} = $retained;
        }
        if ($conflicts === []) {
            return $workbook;
        }
        if (!$detach) {
            throw SpreadsheetsProblems::fromCode(SpreadsheetsProblems::CONFIRM_FORMULA_SHIFT, 409, ['conflicts' => $conflicts]);
        }

        $copy = clone $workbook;
        $copy->native = clone $workbook->native;
        $copy->native->resources[$index] = clone $resource;
        $copy->native->resources[$index]->data = json_encode($map, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return $copy;
    }
}
