<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Domain\Projection;

use FlexCrm\Modules\DynamicProcesses\Domain\Schema\FieldType;
use stdClass;

final class ProjectionField
{
    /** @param array<string, stdClass> $fields */
    public static function readyMappings(array $fields): array
    {
        $ready = [];
        foreach ($fields as $key => $field) {
            $fieldType = FieldType::from($field->field_type);
            $type = $fieldType->projection();
            if ($field->index_state === 'ready' && $type !== null) {
                $ready[self::path($key, $fieldType)] = ['id' => $field->id, 'type' => $type];
            }
        }

        return $ready;
    }

    /** Normalize filter literals to match their stored typed projections. */
    public static function normalize(array $node, array $fields, int $depth = 1): array
    {
        if ($depth > 4) {
            return $node;
        }
        if (in_array($node['op'] ?? null, ['and', 'or'], true) && is_array($node['args'] ?? null)) {
            $node['args'] = array_map(static fn (mixed $child): mixed => is_array($child)
                ? self::normalize($child, $fields, $depth + 1) : $child, $node['args']);

            return $node;
        }
        $path = $node['field'] ?? null;
        if (!is_string($path) || !str_starts_with($path, 'data.') || !array_key_exists('value', $node)) {
            return $node;
        }
        $key = explode('.', $path)[1];
        if (!isset($fields[$key])) {
            return $node;
        }
        $type = FieldType::from($fields[$key]->field_type);
        if (self::path($key, $type) !== $path) {
            return $node;
        }
        $convert = static fn (mixed $value): mixed => match ($type) {
            FieldType::String, FieldType::Enum, FieldType::MultiEnum => is_string($value) ? mb_strtolower(trim($value, ' ')) : $value,
            FieldType::Boolean => is_bool($value) ? (int) $value : $value,
            FieldType::Date => is_string($value) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) === 1
                ? $value.'T00:00:00Z' : $value,
            default => $value,
        };
        $node['value'] = ($node['op'] ?? null) === 'in' && is_array($node['value'])
            ? array_map($convert, $node['value']) : $convert($node['value']);

        return $node;
    }

    private static function path(string $key, FieldType $type): string
    {
        return 'data.'.$key.match ($type) {
            FieldType::Money => '.amount_minor',
            FieldType::Entity => '.id',
            default => '',
        };
    }
}
