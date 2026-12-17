<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Entitlements;

use DateTimeImmutable;
use FlexCrm\Modules\AiMetering\Tests\Integration\AiMeteringPostgresFixture;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;

final class TarifflerFundingCompatibilityTest extends TestCase
{
    private const string MIGRATION = '2026_12_17_000001_expand_entitlements_tariffler_funding_contract';
    private const string SPACE = '01940000-0000-7000-8000-000000000001';
    private const string ASSIGNMENT = '01940000-0000-7000-8000-000000000002';
    private const string METER = '01940000-0000-7000-8000-000000000003';
    private const string POOL = '01940000-0000-7000-8000-000000000004';
    private const string OTHER = '01940000-0000-7000-8000-000000000005';

    private AiMeteringPostgresFixture $fixture;
    private Application $app;
    private PostgresConnection $db;
    private Migrator $migrator;

    protected function tearDown(): void
    {
        try {
            $this->fixture->close();
        } finally {
            HandleExceptions::flushState($this);
            parent::tearDown();
        }
    }

    public function test_fresh_schema_preserves_host_roles_journal_and_vendor_isolation(): void
    {
        $this->boot();
        $migration = 'apps/central/database/migrations/'.self::MIGRATION.'.php';
        $manifest = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/data-ownership.json'), true, flags: JSON_THROW_ON_ERROR);
        $tables = $manifest['planes']['control_plane']['migration_table_access'][$migration];
        self::assertSame([
            'entitlements.trf_binding_windows', 'entitlements.trf_pool_binding_pools',
            'entitlements.trf_pool_bindings', 'entitlements.trf_reservation_parts',
        ], $tables);
        foreach ($tables as $table) {
            self::assertTrue($this->db->scalar(<<<'SQL'
                SELECT relowner = 'cp_owner'::regrole AND has_table_privilege('cp_worker', oid, 'INSERT')
                    AND has_table_privilege('cp_runtime', oid, 'SELECT')
                    AND has_table_privilege('flexcrm_archiver', oid, 'SELECT')
                    AND NOT has_table_privilege('cp_worker', oid, 'DELETE, TRUNCATE')
                    AND NOT has_table_privilege('cp_runtime', oid, 'DELETE, TRUNCATE')
                FROM pg_catalog.pg_class WHERE oid = ?::regclass
                SQL, [$table]), $table);
        }
        self::assertFalse($this->db->scalar("SELECT has_table_privilege('cp_runtime', 'trf_pool_binding_pools', 'INSERT, UPDATE')"));
        self::assertTrue($this->db->scalar(<<<'SQL'
            SELECT to_regclass('entitlements.trf_capacity_holds') IS NULL
                AND to_regclass('entitlements.trf_capacity_allocations') IS NOT NULL
                AND to_regclass('entitlements.trf_grant_freezes') IS NOT NULL
            SQL));
        self::assertFalse($this->app['config']->get('tariffler.auto_load_migrations'));
        self::assertFalse($this->app['config']->get('packman.schema.auto_load_migrations'));
        foreach ($this->migrator->paths() as $path) {
            self::assertDoesNotMatchRegularExpression('~/(?:vendor|\.private[^/]*)/~', $path);
        }
        $journal = $this->migrator->getRepository()->getRan();
        self::assertCount(7, $journal);
        self::assertSame(self::MIGRATION, end($journal));
        self::assertSame([], $this->expand());
        self::assertSame($journal, $this->migrator->getRepository()->getRan());
    }

    public function test_upgrade_rejects_conflicts_atomically_then_preserves_verified_history(): void
    {
        $this->boot(expandFunding: false);
        $before = $this->migrator->getRepository()->getRan();
        $binding = $this->binding('legacy');
        $link = $this->link($binding);
        $chain = $this->db->table('trf_pool_binding_pools');
        $chain->insert(['pool_id' => self::OTHER, 'priority' => 0] + $link);
        $this->refused(fn () => $this->expand());
        self::assertSame($before, $this->migrator->getRepository()->getRan());
        self::assertFalse($this->db->getSchemaBuilder()->hasColumn('entitlements.trf_pool_binding_pools', 'rank'));
        self::assertSame(self::OTHER, (clone $chain)->sole()->pool_id);
        $chain->update(['priority' => 1, 'pool_id' => self::POOL]);
        $this->refused(fn () => $this->expand());
        $chain->update(['pool_id' => self::OTHER]);
        $existing = $this->binding('existing');
        $chain->insert(['priority' => 0] + $this->link($existing));
        $implicit = $this->binding('implicit');
        self::assertCount(1, $this->expand());
        self::assertSame([], $this->expand());
        self::assertSame([...$before, self::MIGRATION], $this->migrator->getRepository()->getRan());
        foreach ([$binding, $existing, $implicit] as $id) {
            $this->assertPrimary($id);
        }
        $secondary = $chain->where('rank', 2)->sole();
        self::assertSame([$binding, self::OTHER, 1, 'secondary_topup', null], [
            $secondary->binding_id, $secondary->pool_id, $secondary->priority, $secondary->role, $secondary->sublimit_key,
        ]);
        $this->refusePrimaryDeletion($binding);
        $this->refusePrimaryDeletion($implicit);
        self::assertTrue($this->db->scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT FROM pg_catalog.pg_trigger WHERE tgrelid = 'entitlements.trf_pool_binding_pools'::regclass
                    AND tgname = 'trf_funding_links_no_truncate' AND tgenabled = 'O'
                    AND tgfoid = 'entitlements.trf_usage_append_only()'::regprocedure
            )
            SQL));
    }

    public function test_runtime_reads_implicit_and_explicit_primary_and_replays_its_own_write(): void
    {
        $this->boot();
        $implicit = $this->binding('implicit');
        $funding = $this->app->make(ConfigureFunding::class);
        $candidate = method_exists($funding, 'rankedPools');
        self::assertSame(0, $this->db->table('trf_pool_binding_pools')->count());
        $args = $this->arguments('direct');
        $decision = new CoverageDecision(DecisionOutcome::Allow, DecisionReason::Allowed,
            assignmentId: self::ASSIGNMENT, coverageSelector: 'implicit', scopeRef: $args[3], includedFunding: $args[1], policyEpoch: 1);
        $row = $funding->bindingAt($this->db, self::SPACE, $decision, self::METER, $args[6])['binding'];
        self::assertSame($implicit, $row->id);
        self::assertSame(self::POOL, $row->pool_id);
        if ($candidate) {
            self::assertSame([1 => self::POOL], $funding->rankedPools($this->db, self::SPACE, $row));
        }

        // Both package versions sign v1. Keep this compatibility profile local to the test.
        $this->app['config']->set('tariffler.digest_version', 1);
        $worker = $this->app['db']->connectUsing('control_plane', $this->db->getConfig(), force: true);
        self::assertSame('cp_worker', $worker->scalar('SELECT session_user'));
        $actor = new Ref('flexcrm', 'service', 'funding');
        $digest = AdminProof::digest($actor, $actor, self::SPACE, ConfigureFunding::BIND_POOL,
            'direct', 'create', 0, ConfigureFunding::bindingInput(...$args));
        $proof = new AdminProof($actor, $actor, self::SPACE, ConfigureFunding::BIND_POOL,
            'direct', 'create', $digest, new DateTimeImmutable('+2 minutes'));
        $receipt = $funding->bindPool($proof, 0, ...$args);
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);
        $replay = $funding->bindPool($proof, 0, ...$args);
        self::assertTrue($replay->replayed);
        self::assertSame($receipt->resultRef, $replay->resultRef);
        $row = $this->db->table('trf_pool_bindings')->where('id', $receipt->resultRef)->sole();
        self::assertSame('exact_leaf', $row->scope_mode);
        self::assertSame($candidate ? 1 : 0, $this->db->table('trf_pool_binding_pools')->count());
        if ($candidate) {
            self::assertSame([1 => self::POOL], $funding->rankedPools($this->db, self::SPACE, $row));
        } else {
            $this->db->table('trf_pool_binding_pools')->insert([
                'rank' => 1, 'role' => 'primary_included', 'sublimit_key' => 'monthly',
            ] + $this->link($row->id));
        }
        $this->assertPrimary($row->id);
        self::assertCount(1, $funding->openBindingWindows(self::SPACE, $row->id, [$args[6]]));
        self::assertFalse($this->db->table('trf_binding_windows')->sole()->ancestor);
        $this->refused(fn () => $this->db->table('trf_binding_windows')->update(['ancestor' => true]));
    }

    public function test_new_links_cannot_change_identity_rank_or_enable_spillover(): void
    {
        $this->boot();
        $id = $this->binding('direct');
        $link = $this->link($id);
        $chain = $this->db->table('trf_pool_binding_pools');
        $bindings = $this->db->table('trf_pool_bindings');
        $this->refused(fn () => $bindings->update(['scope_mode' => 'ancestor_hop']));
        foreach ([
            ['rank' => 1, 'priority' => 1], ['rank' => 2, 'pool_id' => self::OTHER, 'role' => 'secondary_topup'],
            ['priority' => 0, 'pool_id' => self::OTHER], ['priority' => 0, 'meter_id' => (string) Str::uuid7()],
            ['priority' => 0, 'role' => 'secondary_topup'], ['priority' => 0, 'sublimit_key' => 'foreign'],
            ['rank' => 1, 'role' => 'primary_included', 'sublimit_key' => null], [],
        ] as $invalid) {
            $this->refused(fn () => $chain->insert($invalid + $link));
        }
        $this->refused(fn () => $chain->insert(['priority' => 0, 'space_id' => (string) Str::uuid7()] + $link), '23503');
        $chain->insert(['priority' => 0] + $link);
        $this->assertPrimary($id);
        $this->refused(fn () => $chain->insert(['priority' => 0] + $link), '23505');
        foreach ([
            ['rank' => 2, 'priority' => 1, 'role' => 'secondary_topup', 'sublimit_key' => null],
            ['pool_id' => self::OTHER], ['binding_id' => (string) Str::uuid7()], ['sublimit_key' => null],
        ] as $change) {
            $this->refused(fn () => $chain->update($change));
        }
        foreach ([['pool_id' => self::OTHER], ['sublimit_key' => 'changed']] as $change) {
            $this->refused(fn () => $bindings->update($change));
        }
        $this->assertPrimary($id);
    }

    public function test_interrupted_insert_rolls_back_and_concurrent_writers_serialize_on_the_binding(): void
    {
        $this->boot();
        $id = $this->binding('concurrent');
        $other = $this->app['db']->connectUsing('other_worker', $this->db->getConfig());
        self::assertNotSame($this->db->scalar('SELECT pg_backend_pid()'), $other->scalar('SELECT pg_backend_pid()'));
        $link = ['rank' => 1, 'role' => 'primary_included', 'sublimit_key' => 'monthly'] + $this->link($id);
        unset($link['meter_id']);
        $this->db->beginTransaction();
        try {
            $this->db->table('trf_pool_binding_pools')->insert($link);
            $this->assertPrimary($id);
            self::assertSame(0, $other->table('trf_pool_binding_pools')->count());
            $this->refused(fn () => $other->table('trf_pool_bindings')->lock('for update nowait')->get(), '55P03');
        } finally {
            $this->db->rollBack();
        }
        self::assertSame(0, $this->db->table('trf_pool_binding_pools')->count());
        $this->refused(fn () => $this->db->transaction(function () use ($other, $link): void {
            $this->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            self::assertSame(0, $this->db->table('trf_pool_binding_pools')->count());
            $other->table('trf_pool_binding_pools')->insert($link);
            $this->db->table('trf_pool_bindings')->update(['pool_id' => self::OTHER]);
            $this->db->unprepared('SET CONSTRAINTS ALL IMMEDIATE');
        }));
        $this->assertPrimary($id);
    }

    public function test_reservation_parts_keep_legacy_defaults_and_refuse_ancestor_or_secondary_funding(): void
    {
        $this->boot(expandFunding: false);
        $snapshot = (string) Str::uuid7();
        $reservation = (string) Str::uuid7();
        $this->db->table('trf_decision_snapshots')->insert([
            'id' => $snapshot, 'space_id' => self::SPACE, 'format_version' => 1, 'effective_at' => new DateTimeImmutable(),
            'known_seq' => 0, 'original_basis_ref' => 'included', 'period_ref' => 'month',
            'body' => '{}', 'digest' => hash('sha256', '{}'),
        ]);
        $this->db->table('trf_reservations')->insert([
            'id' => $reservation, 'space_id' => self::SPACE, 'snapshot_id' => $snapshot, 'source_ref' => '{}',
            'operation_key' => 'reserve', 'work_ref' => 'work', 'state' => 'held',
            'lease_until' => new DateTimeImmutable('+1 hour'), 'fence' => 1, 'state_version' => 1,
        ]);
        $parts = $this->db->table('trf_reservation_parts');
        $part = [
            'space_id' => self::SPACE, 'reservation_id' => $reservation, 'meter_id' => self::METER,
            'pool_id' => self::POOL, 'included_max' => '1', 'billable_max' => '0',
        ];
        $parts->insert(['id' => (string) Str::uuid7(), 'ordinal' => 1] + $part);
        self::assertCount(1, $this->expand());
        $original = $parts->sole();
        self::assertSame([null, null, '[]'], [$original->rank, $original->role, $original->ancestor_binding_window_ids]);
        $next = ['id' => (string) Str::uuid7(), 'ordinal' => 2, 'rank' => 1, 'role' => 'primary_included'] + $part;
        foreach ([
            ['rank' => 2, 'role' => 'secondary_topup'], ['role' => 'overage_consent'], ['rank' => null],
            ['ancestor_binding_window_ids' => '["foreign"]'], ['ancestor_binding_window_ids' => '{}'],
        ] as $invalid) {
            $this->refused(fn () => $parts->insert($invalid + $next));
        }
        self::assertTrue($parts->insert($next));
    }

    private function boot(bool $expandFunding = true): void
    {
        require_once dirname(__DIR__, 5).'/modules/central/AiMetering/tests/Integration/AiMeteringPostgresFixture.php';
        $this->fixture = new AiMeteringPostgresFixture();
        [$this->app, $this->db] = $this->fixture->boot($expandFunding);
        $this->migrator = $this->app->make(Migrator::class);
        self::assertSame('cp_migrator', $this->app['db']->connection('control_plane')->scalar('SELECT session_user'));
        self::assertSame('cp_worker', $this->db->scalar('SELECT session_user'));
        self::assertSame(19, $this->db->scalar("SELECT current_setting('server_version_num')::int / 10000"));
        $this->db->table('trf_spaces')->insert([
            'id' => self::SPACE, 'seller_namespace' => 'test', 'seller_type' => 'seller', 'seller_external_id' => 'one',
            'environment' => 'test', 'namespace' => 'test', 'space_key' => 'compatibility',
        ]);
        $this->db->table('trf_assignments')->insert(['space_id' => self::SPACE, 'id' => self::ASSIGNMENT, 'assignment_key' => 'base']);
        $this->db->table('trf_meters')->insert([
            'space_id' => self::SPACE, 'id' => self::METER, 'meter_key' => 'credits', 'version' => '1',
            'unit' => 'token', 'scale' => 0, 'aggregation' => 'additive', 'dimension_schema' => '{}',
            'handler_id' => 'test', 'handler_version' => '1', 'digest' => hash('sha256', 'credits'),
        ]);
        foreach ([self::POOL, self::OTHER] as $pool) {
            $base = ['space_id' => self::SPACE, 'meter_id' => self::METER, 'mode' => 'finite_grants'];
            $this->db->table('trf_pools')->insert($base + [
                'id' => $pool, 'pool_key' => $pool, 'owner_ref' => '{}',
                'calendar_ref' => '{}', 'calendar_version' => '1', 'calendar_rules' => '{}',
            ]);
            $this->db->table('trf_pool_balances')->insert($base + ['pool_id' => $pool, 'granted' => '100']);
        }
    }

    private function expand(): array
    {
        return $this->migrator->run([$this->app->databasePath('migrations/'.self::MIGRATION.'.php')]);
    }

    private function arguments(string $selector): array
    {
        return [
            self::ASSIGNMENT, new Ref('test', 'basis', 'included'), $selector, new Ref('test', 'account', 'one'),
            self::METER, self::POOL, new DateTimeImmutable('2026-01-01 UTC'), null, 'monthly', '100',
            new FundingCalendar(new Ref('test', 'calendar', 'month'), '1', 'UTC'),
        ];
    }

    private function binding(string $selector): string
    {
        $id = (string) Str::uuid7();
        $this->db->table('trf_pool_bindings')->insert(ConfigureFunding::bindingInput(...$this->arguments($selector)) + [
            'id' => $id, 'space_id' => self::SPACE, 'binding_key' => $selector, 'revision' => 1,
            'segment' => 1, 'known' => '[1,)', 'recorded_at' => new DateTimeImmutable(),
        ]);

        return $id;
    }

    private function link(string $id): array
    {
        return ['space_id' => self::SPACE, 'binding_id' => $id, 'pool_id' => self::POOL, 'meter_id' => self::METER];
    }

    private function assertPrimary(string $id): void
    {
        $primary = $this->db->table('trf_pool_binding_pools')->where('binding_id', $id)->where('rank', 1)->sole();
        self::assertSame([0, 'primary_included', self::POOL, self::METER, 'monthly'], [
            $primary->priority, $primary->role, $primary->pool_id, $primary->meter_id, $primary->sublimit_key,
        ]);
        self::assertNotNull($primary->created_at);
    }

    private function refusePrimaryDeletion(string $id): void
    {
        $owner = $this->app['db']->connection('control_plane');
        $this->refused(fn () => $owner->transaction(function () use ($owner, $id): void {
            $owner->unprepared('SET LOCAL ROLE cp_owner');
            self::assertSame(1, $owner->table('trf_pool_binding_pools')->where('binding_id', $id)->where('rank', 1)->delete());
            $owner->unprepared('SET CONSTRAINTS ALL IMMEDIATE');
        }));
        $this->assertPrimary($id);
    }

    private function refused(callable $attempt, string $state = '23514'): void
    {
        try {
            $attempt();
            self::fail('PostgreSQL accepted an invalid funding operation.');
        } catch (QueryException $error) {
            self::assertSame($state, $error->getCode(), $error->getMessage());
        }
    }
}
