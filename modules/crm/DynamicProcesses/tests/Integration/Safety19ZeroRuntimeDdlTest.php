<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Tests\Integration;

use FlexCrm\Modules\DynamicProcesses\Domain\Schema\FieldType;

require_once __DIR__.'/SmartProcessPostgresTestCase.php';

final class Safety19ZeroRuntimeDdlTest extends SmartProcessPostgresTestCase
{
    public function testTenFullSchemasLeaveTheCatalogByteIdentical(): void
    {
        $before = $this->catalogHash();
        $ddlBefore = $this->ddlCount();
        self::assertFalse($this->runtime->scalar("SELECT has_schema_privilege(current_user, 'tasks', 'CREATE')"));
        $fields = [];
        foreach (FieldType::cases() as $type) {
            $fields[] = [
                'key' => 'custom_'.$type->value, 'type' => $type->value,
                'is_indexed' => $type->projection() !== null, 'is_unique' => $type->allowsUnique(),
                'is_trgm_indexed' => $type === FieldType::String,
                'options' => in_array($type, [FieldType::Enum, FieldType::MultiEnum], true) ? ['one', 'two'] : [],
            ];
        }
        for ($i = 1; $i <= 10; ++$i) {
            self::assertCount(14, $this->createEntity('catalog_'.$i, $fields)['fields']);
        }
        self::assertSame($before, $this->catalogHash());
        self::assertSame($ddlBefore, $this->ddlCount());
    }

    private function catalogHash(): string
    {
        return $this->admin->scalar(<<<'SQL'
            SELECT md5(string_agg(concat_ws(':', c.oid, c.relname, c.relkind, c.relrowsecurity, c.relforcerowsecurity,
                a.attnum, a.attname, a.atttypid, a.attnotnull), E'\n' ORDER BY c.oid, a.attnum))
            FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            LEFT JOIN pg_catalog.pg_attribute a ON c.oid = a.attrelid AND a.attnum > 0
            WHERE n.nspname = 'tasks'
            SQL);
    }

    private function ddlCount(): string
    {
        $schema = $this->admin->scalar(<<<'SQL'
            SELECT n.nspname FROM pg_catalog.pg_extension e JOIN pg_catalog.pg_namespace n ON n.oid = e.extnamespace
            WHERE e.extname = 'pg_stat_statements'
            SQL);
        self::assertIsString($schema, 'The fixture must enable pg_stat_statements.');
        self::assertMatchesRegularExpression('/\A[a-z_][a-z0-9_]*\z/', $schema);

        return (string) $this->admin->scalar(<<<SQL
            SELECT COALESCE(sum(calls), 0) FROM {$schema}.pg_stat_statements
            WHERE userid = to_regrole('crm_core_runtime')
              AND dbid = (SELECT oid FROM pg_database WHERE datname = current_database())
              AND query ~* '^[[:space:]]*(create[[:space:]]+table|alter[[:space:]]+table)'
            SQL);
    }
}
