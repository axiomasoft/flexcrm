<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Presentation\Http\Requests;


use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
final class StageScopeInput
{
    public static function validate(array $stages): void
    {
        AccessCheckInput::keys($stages, [], ['pipelines', 'default']);
        if (!is_array($stages['pipelines'] ?? [])) {
            self::invalid();
        }
        foreach ($stages['pipelines'] ?? [] as $id => $stage) {
            AccessRequestReader::id($id);
            self::validateRule($stage);
        }
        if (array_key_exists('default', $stages)) {
            self::validateRule($stages['default']);
        }
    }

    private static function validateRule(mixed $stage): void
    {
        if (!is_array($stage)) {
            self::invalid();
        }
        AccessCheckInput::keys($stage, ['visible_stages', 'move_transitions']);
        self::validateNames($stage['visible_stages']);
        if (!is_array($stage['move_transitions'])) {
            self::invalid();
        }
        foreach ($stage['move_transitions'] as $from => $to) {
            self::validateNames([$from]);
            self::validateNames($to);
        }
    }

    private static function validateNames(mixed $names): void
    {
        if (!is_array($names) || !array_is_list($names)) {
            self::invalid();
        }
        foreach ($names as $name) {
            if (!is_string($name) || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1) {
                self::invalid();
            }
        }
    }

    private static function invalid(): never
    {
        throw AccessControlProblems::fromCode('validation_failed', 422);
    }
}
