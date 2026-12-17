<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Entitlements;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\UnsafeMigrationDownException;
use FlexCrm\Modules\AiMetering\Tests\Integration\AiMeteringPostgresFixture;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Funding\ConfigureFunding;

final class TarifflerBindingLockPrivilegeTest extends TestCase
{
    private const string MIGRATION = '2026_12_17_000002_allow_tariffler_binding_runtime_lock';
    private const string SPACE = '01940000-0000-7000-8000-000000000001';
    private const string BINDING = '01940000-0000-7000-8000-000000000002';
    // Match ConfigureFunding's LockOrder query even on the previous Tariffler pin.
    private const string LOCK = 'select * from "trf_pool_bindings" where "space_id" = ? and "id" in (?) order by "id" asc for no key update';

    private AiMeteringPostgresFixture $fixture;
    private Application $app;
    private PostgresConnection $worker;
    private Migrator $migrator;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 5).'/modules/central/AiMetering/tests/Integration/AiMeteringPostgresFixture.php';
        $this->fixture = new AiMeteringPostgresFixture();
        [$this->app, $this->worker] = $this->fixture->boot();
        $this->migrator = $this->app->make(Migrator::class);
        $this->path = $this->app->databasePath('migrations/'.self::MIGRATION.'.php');
        self::assertSame(19, $this->worker->scalar("SELECT current_setting('server_version_num')::int / 10000"));
        self::assertSame('cp_worker', $this->worker->scalar('SELECT session_user'));
        self::assertSame('cp_migrator', $this->app['db']->connection('control_plane')->scalar('SELECT session_user'));
    }

    protected function tearDown(): void
    {
        try {
            $this->fixture->close();
        } finally {
            HandleExceptions::flushState($this);
            parent::tearDown();
        }
    }

    public function test_runtime_locks_and_releases_a_binding_without_becoming_a_writer(): void
    {
        $this->migrate();
        $this->seedBindings();
        $first = $this->runtime('first');
        $second = $this->runtime('second');
        self::assertNotSame($first->scalar('SELECT pg_backend_pid()'), $second->scalar('SELECT pg_backend_pid()'));
        $before = $this->bindings($first);
        self::assertCount(2, $before);

        $first->beginTransaction();
        try {
            self::assertSame($before[self::BINDING], $this->lock($first));
            $this->refused(fn () => $this->lock($second, nowait: true), '55P03');
        } finally {
            $first->rollBack();
        }
        self::assertSame($before[self::BINDING], $this->lock($second, nowait: true));

        foreach ([
            "UPDATE trf_pool_bindings SET scope_mode = 'ancestor_hop' WHERE id = ?",
            "UPDATE trf_pool_bindings SET scope_mode = 'ancestor_hop'",
            'UPDATE trf_pool_bindings SET scope_mode = scope_mode',
            'UPDATE trf_pool_bindings SET scope_mode = DEFAULT WHERE false',
            'UPDATE trf_pool_bindings SET revision = revision + 1',
            'INSERT INTO trf_pool_bindings DEFAULT VALUES',
            'DELETE FROM trf_pool_bindings',
        ] as $sql) {
            $this->refused(fn () => $first->statement($sql, str_contains($sql, '?') ? [self::BINDING] : []), '42501');
        }
        self::assertSame($before, $this->bindings($second));
        $this->refused(fn () => $this->worker->table('trf_pool_bindings')->update(['scope_mode' => 'ancestor_hop']), '23514');
        $this->closeBinding($first);
    }

    public function test_upgrade_replay_and_guarded_rollback_preserve_the_previous_bindings(): void
    {
        $this->seedBindings();
        $runtime = $this->runtime('previous');
        $before = $this->bindings($runtime);
        $journal = $this->migrator->getRepository()->getRan();
        $this->assertPreviousSchema($runtime);
        $this->migrate();
        self::assertSame($before[self::BINDING], $this->lock($runtime));
        self::assertSame($before, $this->bindings($runtime));

        $previous = $_ENV['FLEXCRM_CONFIRM_DESTRUCTIVE_DB'] ?? null;
        try {
            $_ENV['FLEXCRM_CONFIRM_DESTRUCTIVE_DB'] = '';
            try {
                $this->migrator->rollback([$this->path], ['step' => 1]);
                self::fail('Unconfirmed rollback succeeded.');
            } catch (UnsafeMigrationDownException) {
                self::assertSame([...$journal, self::MIGRATION], $this->migrator->getRepository()->getRan());
                self::assertSame($before[self::BINDING], $this->lock($runtime));
            }
            $_ENV['FLEXCRM_CONFIRM_DESTRUCTIVE_DB'] = $this->worker->getDatabaseName();
            self::assertSame([$this->path], $this->migrator->rollback([$this->path], ['step' => 1]));
        } finally {
            if ($previous === null) {
                unset($_ENV['FLEXCRM_CONFIRM_DESTRUCTIVE_DB']);
            } else {
                $_ENV['FLEXCRM_CONFIRM_DESTRUCTIVE_DB'] = $previous;
            }
        }
        self::assertSame($journal, $this->migrator->getRepository()->getRan());
        $this->assertPreviousSchema($runtime);
        self::assertSame($before, $this->bindings($runtime));
        $this->closeBinding($runtime);
    }

    private function migrate(): void
    {
        $manifest = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/data-ownership.json'), true, flags: JSON_THROW_ON_ERROR);
        $access = $manifest['planes']['control_plane']['migration_table_access'];
        self::assertSame(['entitlements.trf_pool_bindings'], $access['apps/central/database/migrations/'.basename($this->path)]);
        self::assertFalse($this->app['config']->get('tariffler.auto_load_migrations'));
        foreach ($this->migrator->paths() as $path) {
            self::assertDoesNotMatchRegularExpression('~/(?:vendor|\.private[^/]*)/~', $path);
        }
        $journal = $this->migrator->getRepository()->getRan();
        self::assertSame('2026_12_17_000001_expand_entitlements_tariffler_funding_contract', end($journal));
        self::assertSame([$this->path], $this->migrator->run([$this->path]));
        self::assertSame([...$journal, self::MIGRATION], $this->migrator->getRepository()->getRan());
        self::assertSame([], $this->migrator->run([$this->path]));
        self::assertSame([...$journal, self::MIGRATION], $this->migrator->getRepository()->getRan());

        self::assertTrue($this->worker->scalar(<<<'SQL'
            SELECT relowner = 'cp_owner'::regrole AND has_table_privilege('cp_runtime', oid, 'SELECT')
                AND NOT has_table_privilege('cp_runtime', oid, 'INSERT, UPDATE, DELETE, TRUNCATE, TRIGGER')
                AND NOT has_any_column_privilege('cp_runtime', oid, 'INSERT, UPDATE WITH GRANT OPTION')
                AND has_table_privilege('cp_worker', oid, 'UPDATE')
                AND has_table_privilege('cp_worker', oid, 'INSERT')
                AND NOT has_table_privilege('cp_worker', oid, 'DELETE, TRUNCATE')
            FROM pg_catalog.pg_class WHERE oid = 'entitlements.trf_pool_bindings'::regclass
            SQL));
        $columns = $this->worker->select(<<<'SQL'
            SELECT attname FROM pg_catalog.pg_attribute
            WHERE attrelid = 'entitlements.trf_pool_bindings'::regclass AND attnum > 0 AND NOT attisdropped
                AND has_column_privilege('cp_runtime', attrelid, attnum, 'UPDATE')
            SQL);
        self::assertSame(['scope_mode'], array_column($columns, 'attname'));
        self::assertTrue($this->worker->scalar(<<<'SQL'
            SELECT t.tgenabled = 'O' AND t.tgtype = 18 AND p.proowner = 'cp_owner'::regrole AND NOT p.prosecdef
                AND p.proconfig = ARRAY['search_path=pg_catalog, pg_temp']
                AND NOT has_function_privilege('cp_runtime', p.oid, 'EXECUTE')
                AND NOT has_function_privilege('cp_worker', p.oid, 'EXECUTE')
            FROM pg_catalog.pg_trigger t JOIN pg_catalog.pg_proc p ON p.oid = t.tgfoid
            WHERE t.tgrelid = 'entitlements.trf_pool_bindings'::regclass AND t.tgname = 'trf_reject_runtime_binding_update_tg'
                AND p.oid = 'entitlements.trf_reject_runtime_binding_update()'::regprocedure
            SQL));
    }

    private function assertPreviousSchema(PostgresConnection $runtime): void
    {
        self::assertTrue($runtime->scalar(<<<'SQL'
            SELECT NOT has_any_column_privilege('entitlements.trf_pool_bindings', 'UPDATE')
                AND to_regprocedure('entitlements.trf_reject_runtime_binding_update()') IS NULL
                AND NOT EXISTS (
                    SELECT FROM pg_catalog.pg_trigger WHERE tgrelid = 'entitlements.trf_pool_bindings'::regclass
                        AND tgname = 'trf_reject_runtime_binding_update_tg'
                )
            SQL));
        $this->refused(fn () => $this->lock($runtime), '42501');
    }

    private function runtime(string $name): PostgresConnection
    {
        $runtime = $this->app['db']->connectUsing($name, array_replace($this->worker->getConfig(), [
            'username' => 'cp_runtime', 'password' => getenv('FLEXCRM_DB_PASSWORD_CP_RUNTIME'),
        ]));
        self::assertTrue($runtime->scalar(<<<'SQL'
            SELECT session_user = 'cp_runtime' AND current_user = 'cp_runtime' AND current_database() = ?
                AND rolcanlogin AND NOT rolsuper AND NOT rolbypassrls AND NOT pg_has_role('cp_owner', 'MEMBER')
            FROM pg_catalog.pg_roles WHERE rolname = current_user
            SQL, [$this->worker->getDatabaseName()]));

        return $runtime;
    }

    private function bindings(PostgresConnection $runtime): array
    {
        return $runtime->table('trf_pool_bindings')->orderBy('id')->get()->keyBy('id')->map(fn ($row) => (array) $row)->all();
    }

    private function lock(PostgresConnection $runtime, bool $nowait = false): array
    {
        return (array) $runtime->selectOne(self::LOCK.($nowait ? ' nowait' : ''), [self::SPACE, self::BINDING], false);
    }

    private function closeBinding(PostgresConnection $runtime): void
    {
        self::assertSame(1, $this->worker->table('trf_pool_bindings')->where('id', self::BINDING)->update(['known' => '[1,2)']));
        self::assertSame('[1,2)', $runtime->table('trf_pool_bindings')->where('id', self::BINDING)->value('known'));
    }

    private function refused(callable $attempt, string $state): void
    {
        try {
            $attempt();
            self::fail('PostgreSQL accepted a forbidden operation.');
        } catch (QueryException $error) {
            self::assertSame($state, $error->getCode(), $error->getMessage());
        }
    }

    private function seedBindings(): void
    {
        $assignment = (string) Str::uuid7();
        $meter = (string) Str::uuid7();
        $pool = (string) Str::uuid7();
        $this->worker->table('trf_spaces')->insert([
            'id' => self::SPACE, 'seller_namespace' => 'test', 'seller_type' => 'seller', 'seller_external_id' => 'one',
            'environment' => 'test', 'namespace' => 'test', 'space_key' => 'lock',
        ]);
        $this->worker->table('trf_assignments')->insert(['space_id' => self::SPACE, 'id' => $assignment, 'assignment_key' => 'base']);
        $this->worker->table('trf_meters')->insert([
            'space_id' => self::SPACE, 'id' => $meter, 'meter_key' => 'credits', 'version' => '1',
            'unit' => 'token', 'scale' => 0, 'aggregation' => 'additive', 'dimension_schema' => '{}',
            'handler_id' => 'test', 'handler_version' => '1', 'digest' => hash('sha256', 'credits'),
        ]);
        $this->worker->table('trf_pools')->insert([
            'space_id' => self::SPACE, 'meter_id' => $meter, 'mode' => 'finite_grants', 'id' => $pool,
            'pool_key' => 'primary', 'owner_ref' => '{}', 'calendar_ref' => '{}', 'calendar_version' => '1', 'calendar_rules' => '{}',
        ]);
        foreach (['first' => self::BINDING, 'other' => (string) Str::uuid7()] as $selector => $id) {
            $input = ConfigureFunding::bindingInput($assignment, new Ref('test', 'basis', 'included'), $selector,
                new Ref('test', 'account', 'one'), $meter, $pool, new DateTimeImmutable('2026-01-01 UTC'));
            $this->worker->table('trf_pool_bindings')->insert($input + [
                'id' => $id, 'space_id' => self::SPACE, 'binding_key' => $selector, 'revision' => 1,
                'segment' => 1, 'known' => '[1,)', 'recorded_at' => new DateTimeImmutable(),
            ]);
        }
    }
}
