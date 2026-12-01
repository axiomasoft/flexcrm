<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Services;

use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;

final class TaskFieldPaths
{
    /** @param array<string, mixed> $record @return list<string> */
    public static function forRecord(array $record): array
    {
        $paths = array_keys($record);
        if (is_array($record['custom_data'] ?? null)) {
            self::collect($record['custom_data'], 'custom_data', $paths);
        }

        return array_values(array_unique($paths));
    }

    /** @param array<mixed> $values @param list<string> $paths */
    private static function collect(array $values, string $parent, array &$paths): void
    {
        foreach ($values as $key => $value) {
            $path = $parent;
            if (is_string($key)) {
                $path = $parent.'.'.$key;
                if (str_contains($key, '.') || !ResolvedFieldPolicy::validPath($path)) {
                    continue;
                }
                $paths[] = $path;
            }
            if (is_array($value)) {
                self::collect($value, $path, $paths);
            }
        }
    }
}
