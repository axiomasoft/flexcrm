<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Integration;

use FlexCrm\Verticals\Construction\Infrastructure\Eloquent\ConstructionRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgEstimateRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgWorkOrderRepository;
use Illuminate\Container\Container;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('construction-db')]
final class ConstructionMigrationCompatibilityTest extends TestCase
{
    private const string SITE_SCHEMA = '2026_01_01_000100_create_vert_construction_schema';
    private const string SITE_RLS = '2026_01_01_000200_apply_vert_construction_rls';
    private const string SITE_GRANTS = '2026_12_08_000095_reconcile_construction_site_grants';
    private const string ACCOUNT = '01980000-0000-7000-8000-000000000001';
    private const string COMPANY = '01980000-0000-7000-8000-000000000002';

    private PostgresConnection $db;
    private Container $previousContainer;
    private string $siteDir;

    protected function setUp(): void
    {
        $dsn = getenv('FLEXCRM_CONSTRUCTION_DSN');
        self::assertNotFalse($dsn, 'Set FLEXCRM_CONSTRUCTION_DSN for a disposable PostgreSQL 19 database with its cluster roles and access helpers.');
        $pdo = new PDO($dsn, getenv('FLEXCRM_CONSTRUCTION_DB_USER') ?: null, getenv('FLEXCRM_CONSTRUCTION_DB_PASSWORD') ?: null);
        $name = $pdo->query('SELECT current_database()')->fetchColumn();
        self::assertSame('testing', getenv('APP_ENV'));
        self::assertMatchesRegularExpression('/\Aflexcrm_test_[a-z0-9_]+\z/', $name);
        self::assertSame(19, (int) $pdo->query("SELECT current_setting('server_version_num')::integer / 10000")->fetchColumn());

        $this->db = new PostgresConnection($pdo, $name);
        $this->previousContainer = Container::getInstance();
        $container = new Container();
        $container->instance('db', new class($this->db) {
            public function __construct(private PostgresConnection $db) {}
            public function connection(): PostgresConnection { return $this->db; }
        });
        Container::setInstance($container);
        $this->siteDir = dirname(__DIR__, 2).'/migrations/vert-construction/';
        $this->db->beginTransaction();
        $this->db->statement("SET LOCAL lock_timeout = '2s'");
        if ($this->db->scalar("SELECT to_regnamespace('vert_construction') IS NOT NULL")) {
            $this->db->statement('ALTER SCHEMA vert_construction RENAME TO cns_test_previous_schema');
        }
        // Keep the installed journal, if any, intact. Record each test's actual historical migrations
        // through the original bounded entry point while this transaction owns its own meta schema.
        if ($this->db->scalar("SELECT to_regnamespace('meta') IS NOT NULL")) {
            $this->db->statement('ALTER SCHEMA meta RENAME TO cns_test_previous_journal');
        }
        $this->apply(dirname(__DIR__, 5).'/apps/crm/database/migrations/2026_01_01_000001_create_tenant_meta_journal_and_binding.php');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->transactionLevel() > 0) {
            $this->db->rollBack();
        }
        if (isset($this->previousContainer)) {
            Container::setInstance($this->previousContainer);
        }
    }

    public function test_object_rows_foreign_keys_acls_and_guards_survive_the_site_installation(): void
    {
        $this->installObjectPack();
        $this->db->statement('CREATE TABLE vert_construction.unrelated_fixture (id integer)');
        $this->asRuntime();
        $object = $this->db->scalar("INSERT INTO vert_construction.cns_objects (company_id, code, name) VALUES (?, 'o', 'Object') RETURNING id", [self::COMPANY]);
        $estimate = $this->db->scalar("INSERT INTO vert_construction.cns_estimates (company_id, object_id, estimate_code, method, normative_base)
            VALUES (?, ?, 'OBJ-1', 'rim', 'base') RETURNING id", [self::COMPANY, $object]);
        $section = $this->db->scalar("INSERT INTO vert_construction.cns_estimate_sections (company_id, estimate_id, code) VALUES (?, ?, 's1') RETURNING id", [self::COMPANY, $estimate]);
        $item = $this->db->scalar('INSERT INTO vert_construction.cns_estimate_items (company_id, estimate_id, section_id, position_no, qty)
            VALUES (?, ?, ?, 1, 3) RETURNING id', [self::COMPANY, $estimate, $section]);
        $order = $this->db->scalar("INSERT INTO vert_construction.cns_work_orders (company_id, object_id, title, assignee_kind)
            VALUES (?, ?, 'Object order', 'own_crew') RETURNING id", [self::COMPANY, $object]);
        self::assertSame('OBJ-1', ConstructionRepository::table($this->db, 'estimates', self::COMPANY)->where('id', $estimate)->value('estimate_code'));
        self::assertSame('Object order', ConstructionRepository::table($this->db, 'work_orders', self::COMPANY)->where('id', $order)->value('title'));
        $before = $this->objectIdentity('');

        $this->apply($this->siteDir.'revisions/v2/'.self::SITE_SCHEMA.'.php');
        $this->apply($this->siteDir.'revisions/v2/'.self::SITE_RLS.'.php');
        $this->apply($this->siteDir.self::SITE_GRANTS.'.php');
        self::assertEquals($before, $this->objectIdentity('object_'));
        self::assertFalse($this->db->scalar("SELECT has_table_privilege('crm_core_runtime', 'vert_construction.unrelated_fixture', 'UPDATE')"));
        self::assertSame(26, $this->db->scalar("SELECT count(*) FROM pg_class WHERE relnamespace = 'vert_construction'::regnamespace
            AND relkind = 'r' AND relrowsecurity AND relforcerowsecurity"));

        $this->asRuntime();
        self::assertSame('OBJ-1', ConstructionRepository::table($this->db, 'estimates', self::COMPANY)->where('id', $estimate)->value('estimate_code'));
        self::assertSame('Object order', ConstructionRepository::table($this->db, 'work_orders', self::COMPANY)->where('id', $order)->value('title'));
        $this->db->update("UPDATE vert_construction.cns_object_estimates SET status = 'approved_immutable', legal_hold_id = uuidv7() WHERE id = ?", [$estimate]);
        self::assertSame(1, ConstructionRepository::table($this->db, 'estimate_items', self::COMPANY)->where('id', $item)->update(['approved_co_delta_qty' => 1]));
        $this->rejects('55000', 'CNS_ESTIMATE_IMMUTABLE', fn () => $this->db->update('UPDATE vert_construction.cns_object_estimate_items SET qty = 4 WHERE id = ?', [$item]));
        $this->rejects('55000', 'CNS_ESTIMATE_IMMUTABLE', fn () => $this->db->insert("INSERT INTO vert_construction.cns_estimate_resources
            (company_id, estimate_item_id, resource_type, ksr_code, price_source, norm_per_unit, qty_total)
            VALUES (?, ?, 'work', 'unit', 'quote', 1, 1)", [self::COMPANY, $item]));

        $site = $this->makeSite();
        // Reuse identifiers deliberately, so a repository or trigger routed to the other pack is observable.
        $this->db->insert("INSERT INTO vert_construction.cns_estimates
            (id, account_id, company_id, site_id, estimate_number, title, methodology, price_level_quarter, total_gross_minor, created_by)
            VALUES (?, ?, ?, ?, 'SITE-1', 'Site estimate', 'rim_421pr', '2026Q4', 0, uuidv7())", [$estimate, self::ACCOUNT, self::COMPANY, $site]);
        $this->db->insert("INSERT INTO vert_construction.cns_estimate_items
            (id, account_id, company_id, estimate_id, section_code, line_no, normative_code, item_kind, name, okei_unit_code, unit_label,
             quantity, unit_price_net_minor, line_net_minor)
            VALUES (?, ?, ?, ?, 's1', 1, 'norm', 'work', 'Work', 'm', 'm', 10, 0, 0)", [$item, self::ACCOUNT, self::COMPANY, $estimate]);
        $this->db->insert("INSERT INTO vert_construction.cns_work_orders
            (id, account_id, company_id, site_id, estimate_id, order_number, title, assignee_user_id, supervisor_user_id, planned_start_date, planned_end_date)
            VALUES (?, ?, ?, ?, ?, '1', 'Site order', uuidv7(), uuidv7(), current_date, current_date)", [$order, self::ACCOUNT, self::COMPANY, $site, $estimate]);
        $siteEstimates = new PgEstimateRepository($this->db);
        $siteEstimate = $siteEstimates->findById(self::ACCOUNT, self::COMPANY, $estimate);
        self::assertSame('SITE-1', $siteEstimate?->estimateNumber);
        $siteEstimates->saveEstimate($siteEstimate);
        self::assertSame('10.000000', $siteEstimates->listItems(self::ACCOUNT, self::COMPANY, $estimate)[0]->quantityFixed6);
        $siteOrders = new PgWorkOrderRepository($this->db);
        $siteOrder = $siteOrders->findById(self::ACCOUNT, self::COMPANY, $order);
        self::assertSame('Site order', $siteOrder?->title);
        $siteOrders->save($siteOrder);
        self::assertSame('3.0000', ConstructionRepository::table($this->db, 'estimate_items')->where('id', $item)->value('qty'));

        $act = $this->db->scalar("INSERT INTO vert_construction.cns_ks2_acts
            (account_id, company_id, site_id, estimate_id, act_number, accounting_direction, counterparty_company_id,
             period_start, period_end, act_date, total_gross_minor, created_by)
            VALUES (?, ?, ?, ?, '1', 'receivable_sale', uuidv7(), current_date, current_date, current_date, 0, uuidv7()) RETURNING id",
            [self::ACCOUNT, self::COMPANY, $site, $estimate]);
        $this->db->statement('SET LOCAL ROLE crm_core_worker');
        self::assertSame(1, $this->db->update("UPDATE vert_construction.cns_ks2_acts SET edo_package_id = 'pending:1' WHERE id = ?", [$act]));
        $this->rejects('42501', 'permission denied', fn () => $this->db->update('UPDATE vert_construction.cns_ks2_acts SET statutory_hold_until = NULL WHERE id = ?', [$act]));
        self::assertSame(1, $this->db->update("UPDATE vert_construction.cns_estimates SET validation_421pr_status = 'passed' WHERE id = ?", [$estimate]));
        $this->rejects('42501', 'permission denied', fn () => $this->db->update('UPDATE vert_construction.cns_estimates SET total_net_minor = 1 WHERE id = ?', [$estimate]));
        $this->rejects('42501', 'permission denied', fn () => $this->db->select('SELECT id FROM vert_construction.cns_sites'));
        $this->db->statement("SET LOCAL flexcrm.read_verticals = ''");
        self::assertNull($siteEstimates->findById(self::ACCOUNT, self::COMPANY, $estimate));
        $this->asRuntime();
        $this->db->update("UPDATE vert_construction.cns_ks2_acts SET status = 'accepted_final', statutory_hold_until = current_date + interval '5 years' WHERE id = ?", [$act]);
        $this->rejects('P0001', 'ks2_statutory_hold_delete_forbidden', fn () => $this->db->delete('DELETE FROM vert_construction.cns_ks2_acts WHERE id = ?', [$act]));
        $this->db->update("UPDATE vert_construction.cns_estimates SET status = 'approved' WHERE id = ?", [$estimate]);
        $this->db->statement('SET LOCAL ROLE crm_core_worker');
        self::assertSame(0, $this->db->update("UPDATE vert_construction.cns_ks2_acts SET edo_package_id = 'tamper' WHERE id = ?", [$act]));
        self::assertSame(0, $this->db->update("UPDATE vert_construction.cns_estimates SET validation_421pr_status = 'failed' WHERE id = ?", [$estimate]));
        $this->db->statement("SET LOCAL flexcrm.account_id = '01980000-0000-7000-8000-000000000003'");
        self::assertNull($siteEstimates->findById(self::ACCOUNT, self::COMPANY, $estimate));
    }

    public function test_historical_site_only_journal_retains_its_rows_and_requires_review_for_ambiguous_grants(): void
    {
        $this->db->statement('CREATE SCHEMA vert_construction AUTHORIZATION crm_core_owner');
        $this->db->statement('CREATE TABLE vert_construction.unrelated_fixture (id integer)');
        $this->db->statement('SET LOCAL search_path = pg_catalog, ext, pg_temp');
        foreach ([83 => self::SITE_SCHEMA, 84 => self::SITE_RLS] as $seq => $name) {
            $file = $this->siteDir.$name.'.php';
            $this->apply($file);
            $this->db->selectOne("SELECT meta.record_migration_applied_v1(?, ?, 'vertical', 'vertical_packs', 'expand', ?, 1)", [
                $seq, 'vertical:'.$name, hash_file('sha256', $file),
            ]);
        }
        $journal = $this->db->select('SELECT * FROM meta.list_applied_migrations_v1() ORDER BY seq');
        $this->asRuntime();
        $site = $this->makeSite();
        $oid = $this->db->scalar("SELECT 'vert_construction.cns_sites'::regclass::oid");
        $this->apply($this->siteDir.'revisions/v2/'.self::SITE_SCHEMA.'.php');
        self::assertNull($this->db->scalar("SELECT to_regclass('vert_construction.cns_object_estimates')"));
        try {
            $this->apply($this->siteDir.self::SITE_GRANTS.'.php');
            self::fail('Historical blanket access on an unclassified table was accepted.');
        } catch (LogicException $failure) {
            self::assertStringContainsString('owner review for: unrelated_fixture', $failure->getMessage());
        }
        self::assertTrue($this->db->scalar("SELECT has_table_privilege('crm_core_runtime', 'vert_construction.unrelated_fixture', 'UPDATE')"));
        $this->db->statement('REVOKE ALL ON vert_construction.unrelated_fixture FROM crm_core_runtime');
        $this->apply($this->siteDir.self::SITE_GRANTS.'.php');
        $this->apply($this->siteDir.self::SITE_GRANTS.'.php');
        self::assertEquals($journal, $this->db->select('SELECT * FROM meta.list_applied_migrations_v1() ORDER BY seq'));
        self::assertSame($oid, $this->db->scalar("SELECT 'vert_construction.cns_sites'::regclass::oid"));
        $this->asRuntime();
        self::assertSame('Site', $this->db->scalar('SELECT name FROM vert_construction.cns_sites WHERE id = ?', [$site]));
    }

    public function test_rejects_an_ambiguous_object_layout_before_renaming_any_relation(): void
    {
        $this->installObjectPack();
        $before = $this->objectIdentity('');
        $this->db->statement('ALTER TABLE vert_construction.cns_estimates ADD COLUMN site_id uuid');
        try {
            $this->apply($this->siteDir.'revisions/v2/'.self::SITE_SCHEMA.'.php');
            self::fail('Hybrid Construction schema was accepted.');
        } catch (LogicException $failure) {
            self::assertStringContainsString('Unrecognized or mixed Construction', $failure->getMessage());
        }
        self::assertEquals($before, $this->objectIdentity(''));
        self::assertNull($this->db->scalar("SELECT to_regclass('vert_construction.cns_object_estimates')"));
        self::assertNull($this->db->scalar("SELECT to_regclass('vert_construction.cns_sites')"));
    }

    private function installObjectPack(): void
    {
        $base = dirname(__DIR__, 2).'/database/migrations/';
        $this->apply($base.'2026_01_01_000010_create_tenant_vert_construction_17_tables_and_triggers.php');
        $this->apply($base.'2026_12_01_000001_add_construction_estimate_validation_intent.php');
    }

    private function apply(string $file): void
    {
        $this->db->statement('RESET SESSION AUTHORIZATION');
        $this->db->statement('SET LOCAL SESSION AUTHORIZATION crm_core_migrator');
        (require $file)->up();
    }

    private function asRuntime(): void
    {
        $this->db->statement('RESET SESSION AUTHORIZATION');
        $this->db->statement('SET LOCAL ROLE crm_core_runtime');
        $this->db->selectOne("SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true),
            set_config('flexcrm.visible_company_ids', ?, true), set_config('flexcrm.active_role_slug', 'company_owner', true),
            set_config('flexcrm.read_verticals', 'construction', true), set_config('flexcrm.write_verticals', 'construction', true)",
            [self::ACCOUNT, self::COMPANY, '{'.self::COMPANY.'}']);
    }

    private function makeSite(): string
    {
        return $this->db->scalar("INSERT INTO vert_construction.cns_sites
            (account_id, company_id, wbs_path, code, name, site_kind, owner_user_id)
            VALUES (?, ?, 'root', 'site', 'Site', 'project_site', uuidv7()) RETURNING id", [self::ACCOUNT, self::COMPANY]);
    }

    private function objectIdentity(string $prefix): array
    {
        $names = array_map(static fn (string $tail): string => 'cns_'.$prefix.$tail, ['estimates', 'estimate_items', 'work_orders']);
        return $this->db->select(<<<'SQL'
            SELECT c.oid, c.relacl, c.relrowsecurity, c.relforcerowsecurity,
                ARRAY(SELECT t.oid FROM pg_trigger t WHERE t.tgrelid = c.oid ORDER BY t.oid) AS triggers,
                ARRAY(SELECT k.oid FROM pg_constraint k WHERE k.conrelid = c.oid OR k.confrelid = c.oid ORDER BY k.oid) AS constraints
            FROM pg_class c WHERE c.relnamespace = 'vert_construction'::regnamespace
                AND c.relname = ANY(CAST(? AS text[])) ORDER BY c.oid
            SQL, ['{'.implode(',', $names).'}']);
    }

    private function rejects(string $state, string $reason, callable $work): void
    {
        $this->db->statement('SAVEPOINT cns_rejection');
        try {
            $work();
            self::fail('Expected '.$state);
        } catch (QueryException $error) {
            self::assertSame($state, $error->getCode());
            self::assertStringContainsString($reason, $error->getMessage());
        } finally {
            $this->db->statement('ROLLBACK TO SAVEPOINT cns_rejection');
        }
    }
}
