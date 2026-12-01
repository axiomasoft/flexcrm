<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain;

use LogicException;

final class ZeroRuntimeDdlGuard
{
    public static function assertConfiguration(array $schema, array $modules, array $verticals): void
    {
        if (($schema['auto_load_migrations'] ?? null) !== false
            || ($schema['ddl_mode'] ?? null) !== 'schema_set_managed'
            || ($modules['ddl_mode'] ?? null) !== 'schema_set_managed'
            || ($verticals['ddl_mode'] ?? null) !== 'schema_set_managed') {
            throw new LogicException('Verticals require Packman schema-set management with vendor migrations disabled.');
        }
    }

    public static function assertLogicalClaims(iterable $types): void
    {
        foreach ($types as $type) {
            if (!in_array($type, ['role', 'seed', 'blueprint'], true)) {
                throw new LogicException('A vertical registered a non-logical ownership claim.');
            }
        }
    }

    public static function assertDrafts(iterable $templates): void
    {
        foreach ($templates as $template) {
            if (($template['status'] ?? null) !== 'draft') {
                throw new LogicException('Vertical process templates must be drafts.');
            }
        }
    }
}
