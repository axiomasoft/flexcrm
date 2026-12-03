<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Runtime\Services;

use FlexCrm\Modules\Workflows\Contracts\FieldPathReader;

final class WorkflowFieldPaths implements FieldPathReader
{
    public function inputPaths(array $data): array
    {
        return self::input($data);
    }
    /** @return list<string> */
    public static function input(array $data): array
    {
        $paths = [];
        self::collect($data, '', $paths, 0);

        return array_keys($paths);
    }

    private static function collect(array $data, string $parent, array &$paths, int $depth): void
    {
        if ($depth > 32) {
            return;
        }
        foreach ($data as $key => $value) {
            $path = match (true) {
                is_int($key) => $parent,
                $parent === '' => $key,
                default => $parent.'.'.$key,
            };
            if ($path === '' || is_string($key) && (strlen($path) > 255 || str_contains($key, '.')
                || !\FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy::validPath($path))) {
                continue;
            }
            $paths[$path] = true;
            if (is_array($value)) {
                self::collect($value, $path, $paths, $depth + 1);
            }
        }
    }

    /** @return list<string> */
    public static function catalog(array $base): array
    {
        $fields = $base;
        foreach (array_intersect($base, ['graph_json', 'blueprint_json']) as $container) {
            $fields = [...$fields, ...self::graph($container)];
            if ($container === 'blueprint_json') {
                $fields[] = $container.'.graph';
                $fields = [...$fields, ...self::graph($container.'.graph'), ...self::trigger($container.'.trigger')];
            }
        }
        if (in_array('trigger_config', $base, true)) {
            $fields = [...$fields, ...self::trigger('trigger_config'), 'last_validation.digest'];
        }

        return $fields;
    }

    private static function graph(string $prefix): array
    {
        $keys = [
            'nodes', 'edges', 'max_rework_rounds', 'field_schema_id', 'nodes.id', 'nodes.type', 'nodes.join', 'nodes.action',
            'nodes.topology', 'nodes.quorum_weight', 'nodes.rework_policy', 'nodes.sla_seconds', 'nodes.forbid_self_approval',
            'nodes.allow_delegation', 'nodes.delay_seconds', 'nodes.signal', 'nodes.approvers', 'nodes.approvers.type',
            'nodes.approvers.user_id', 'nodes.approvers.department_id', 'nodes.approvers.role', 'nodes.approvers.weight',
            'nodes.approvers.ambiguous_dept_policy', 'edges.from', 'edges.to',
        ];

        return [
            ...array_map(static fn (string $key): string => $prefix.'.'.$key, $keys),
            ...self::expression($prefix.'.filter'), ...self::expression($prefix.'.edges.when'),
        ];
    }

    private static function trigger(string $prefix): array
    {
        return [$prefix, $prefix.'.event', $prefix.'.entity_scope_id', ...self::expression($prefix.'.filter')];
    }

    private static function expression(string $prefix): array
    {
        $fields = [$prefix];
        for ($level = 1; $level <= 8; $level++) {
            foreach (['op', 'var', 'type', 'value', 'money', 'money.amount_minor', 'money.currency', 'list', 'args'] as $name) {
                $fields[] = $prefix.'.'.$name;
            }
            $prefix .= '.args';
        }

        return $fields;
    }
}
