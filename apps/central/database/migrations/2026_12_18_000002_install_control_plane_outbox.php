<?php

declare(strict_types=1);

use FlexCMS\Outbox\Schema\OutboxRoleMap;
use FlexCMS\Outbox\Schema\OutboxSchemaConfig;
use FlexCMS\Outbox\Schema\SchemaDdlBuilder;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'control_plane';

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $db->unprepared(<<<'SQL'
            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = pg_catalog, pg_temp;
            SET LOCAL lock_timeout = '2s';
            CREATE SCHEMA IF NOT EXISTS cp_integration AUTHORIZATION cp_owner;
            SQL);

        if (! $db->scalar(<<<'SQL'
            SELECT current_setting('server_version_num')::integer / 10000 = 19
               AND nspowner = 'cp_owner'::regrole
               AND NOT EXISTS (SELECT FROM pg_class WHERE relnamespace = n.oid AND relowner <> n.nspowner)
               AND NOT EXISTS (SELECT FROM pg_proc WHERE pronamespace = n.oid AND proowner <> n.nspowner)
            FROM pg_namespace n WHERE nspname = 'cp_integration'
            SQL)) {
            throw new LogicException('Central outbox requires PostgreSQL 19 and cp_owner ownership.');
        }

        $builder = new SchemaDdlBuilder();
        if ($db->scalar("SELECT EXISTS (SELECT FROM pg_class WHERE relnamespace = 'cp_integration'::regnamespace)")) {
            $this->assertCompatible($db, $builder);
        }

        $db->unprepared($builder->buildInstallSql(
            config: new OutboxSchemaConfig(schema: 'cp_integration'),
            roleMap: new OutboxRoleMap(
                roleToCellMap: ['cp_runtime' => 'central', 'cp_worker' => 'central'],
                publisherRoles: ['cp_runtime', 'cp_worker'],
                workerRoles: ['cp_worker'],
                ownerRole: 'cp_owner',
            ),
            anchorUtc: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            daysBefore: 3,
            daysAhead: 30,
        ));
        $db->unprepared('RESET ROLE');
    }

    private function assertCompatible(Connection $db, SchemaDdlBuilder $builder): void
    {
        // Compare an earlier installation to the chassis itself. Discard the reference
        // schema within this transaction before refreshing any routines or grants.
        $db->unprepared('SAVEPOINT outbox_reference; CREATE SCHEMA cp_outbox_reference');
        $db->unprepared($builder->buildTablesSql(new OutboxSchemaConfig(schema: 'cp_outbox_reference')));
        $compatible = $db->scalar(<<<'SQL'
            WITH parents AS (
                SELECT c.relnamespace, c.relname, c.relkind, c.relpersistence,
                       CASE WHEN c.relkind = 'p' THEN pg_get_partkeydef(c.oid) END AS partition_key,
                       ARRAY(
                           SELECT ROW(a.attname, a.atttypid, a.atttypmod, a.attnotnull, a.attgenerated,
                                      a.attidentity, pg_get_expr(d.adbin, d.adrelid))::text
                           FROM pg_attribute a LEFT JOIN pg_attrdef d
                             ON d.adrelid = a.attrelid AND d.adnum = a.attnum
                           WHERE a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
                           ORDER BY a.attnum
                       ) AS columns,
                       ARRAY(
                           SELECT pg_get_constraintdef(k.oid) FROM pg_constraint k
                           WHERE k.conrelid = c.oid ORDER BY 1
                       ) AS constraints
                FROM pg_class c
                WHERE c.relnamespace IN ('cp_integration'::regnamespace, 'cp_outbox_reference'::regnamespace)
                  AND c.relkind IN ('r', 'p') AND NOT c.relispartition
            )
            SELECT NOT EXISTS (
                SELECT FROM (SELECT * FROM parents WHERE relnamespace = 'cp_integration'::regnamespace) actual
                FULL JOIN (SELECT * FROM parents WHERE relnamespace = 'cp_outbox_reference'::regnamespace) expected
                    USING (relname, relkind, relpersistence, columns, constraints)
                WHERE actual.relname IS NULL OR expected.relname IS NULL
                   OR actual.partition_key IS DISTINCT FROM expected.partition_key
            )
            SQL);
        $db->unprepared('ROLLBACK TO SAVEPOINT outbox_reference; RELEASE SAVEPOINT outbox_reference');
        if (! $compatible) {
            throw new LogicException('Incompatible existing Central outbox. Preserve it for an explicit upgrade.');
        }
    }

    public function down(): void
    {
        throw new LogicException('Roll back the application with pending Central outbox data retained.');
    }
};
