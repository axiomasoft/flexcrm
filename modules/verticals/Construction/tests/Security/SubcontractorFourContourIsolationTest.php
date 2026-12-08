<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Security;

use FlexCrm\Verticals\Construction\Domain\SubcontractorDtoStripper;
use FlexCrm\Verticals\Construction\Infrastructure\Eloquent\ConstructionPolicies;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

abstract class ConstructionDatabaseTest extends TestCase
{
    protected const ACCOUNT = 'be35cf8b-8501-4424-98a5-d47dab620d23';
    protected const CONTRACTOR = 'fe87b426-128b-4e7e-b411-307efa270a97';

    protected function connection(): PDO
    {
        $dsn = getenv('FLEXCRM_CONSTRUCTION_DSN');
        self::assertNotFalse($dsn, 'Set FLEXCRM_CONSTRUCTION_DSN to a migrated disposable tenant database.');
        $db = new PDO($dsn, getenv('FLEXCRM_CONSTRUCTION_DB_USER') ?: null,
            getenv('FLEXCRM_CONSTRUCTION_DB_PASSWORD') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('SET ROLE crm_core_runtime');
        $db->exec('SET search_path = pg_catalog, vert_construction');
        return $db;
    }

    protected function scope(PDO $db, string $company, ?string $role = 'company_owner'): void
    {
        $this->sql($db, "SELECT set_config('flexcrm.account_id', ?, false),
            set_config('flexcrm.company_id', ?, false), set_config('flexcrm.visible_company_ids', ?, false),
            set_config('flexcrm.actor_crm_company_id', ?, false)", [self::ACCOUNT, $company, '{'.$company.'}', self::CONTRACTOR]);
        if ($role !== null) {
            $this->sql($db, "SELECT set_config('flexcrm.active_role_slug', ?, false)", [$role]);
        }
    }

    protected function fixture(PDO $db, int $qty = 1): array
    {
        $company = $db->query('SELECT gen_random_uuid()')->fetchColumn();
        $this->scope($db, $company);
        $object = $this->sql($db, "INSERT INTO cns_objects (company_id,code,name) VALUES (?, 'obj', 'Project') RETURNING id", [$company])->fetchColumn();
        $estimate = $this->sql($db, "INSERT INTO cns_object_estimates (company_id,object_id,estimate_code,method,normative_base)
            VALUES (?,?,'est','rim','base') RETURNING id", [$company, $object])->fetchColumn();
        $section = $this->sql($db, "INSERT INTO cns_estimate_sections (company_id,estimate_id,code)
            VALUES (?,?,'s') RETURNING id", [$company, $estimate])->fetchColumn();
        $item = $this->sql($db, 'INSERT INTO cns_object_estimate_items (company_id,estimate_id,section_id,position_no,qty)
            VALUES (?,?,?,1,?) RETURNING id', [$company, $estimate, $section, $qty])->fetchColumn();

        return [$company, $object, $estimate, $item];
    }

    protected function act(PDO $db, array $fixture, int $qty = 1, string $kind = 'ks2'): string
    {
        [$company, $object, $estimate, $item] = $fixture;
        $id = $this->sql($db, "INSERT INTO cns_ks_acts (company_id,object_id,estimate_id,act_number,act_kind,act_direction,period_from,period_to)
            VALUES (?,?,?,'ks',?,'client_outbound',CURRENT_DATE,CURRENT_DATE) RETURNING id", [$company, $object, $estimate, $kind])->fetchColumn();
        $this->sql($db, 'INSERT INTO cns_ks_act_lines (company_id,ks_act_id,estimate_item_id,line_no,accepted_qty,unit_price_minor,line_total_minor)
            VALUES (?,?,?,1,?,100,?)', [$company, $id, $item, $qty, $qty * 100]);
        return $id;
    }

    protected function transition(PDO $db, string $id, string $status): void
    {
        $this->sql($db, 'UPDATE cns_ks_acts SET status = ? WHERE id = ?', [$status, $id]);
    }

    protected function lock(PDO $db, string $id): void
    {
        $this->sql($db, "UPDATE cns_ks_acts SET status = 'signed_locked', vaulter_ref = 'vaulter:drive:node:revision',
            legal_hold_id = gen_random_uuid() WHERE id = ?", [$id]);
    }

    protected function sql(PDO $db, string $sql, array $bindings = []): \PDOStatement
    {
        $statement = $db->prepare($sql);
        $statement->execute($bindings);
        return $statement;
    }

    protected function rejects(string $state, string $code, callable $attempt): void
    {
        try {
            $attempt();
            self::fail('Expected SQLSTATE '.$state);
        } catch (PDOException $error) {
            self::assertSame($state, $error->errorInfo[0]);
            self::assertStringContainsString($code, $error->errorInfo[2]);
        }
    }
}

#[Group('construction-db')]
final class SubcontractorFourContourIsolationTest extends ConstructionDatabaseTest
{
    public function testRuntimeRoleRequiresKnownClassificationAndOnlySeesAssignedWorkOrders(): void
    {
        $db = $this->connection();
        [$company, $object] = $this->fixture($db);

        $tables = $db->query("SELECT relname FROM pg_class WHERE relnamespace = 'vert_construction'::regnamespace
            AND relkind = 'r' AND relrowsecurity AND relforcerowsecurity ORDER BY relname")->fetchAll(\PDO::FETCH_COLUMN);
        $expected = array_map(static fn (string $table): string => match ($table) {
            'cns_estimates', 'cns_estimate_items', 'cns_work_orders' => 'cns_object_'.substr($table, 4),
            default => $table,
        }, ConstructionPolicies::TABLES);
        $all = [...$expected, 'cns_sites', 'cns_estimates', 'cns_estimate_items', 'cns_work_orders',
            'cns_work_order_progress', 'cns_ks2_acts', 'cns_ks2_lines', 'cns_ks3_certificates', 'cns_site_contractors'];
        sort($all);
        self::assertSame($all, $tables);

        $withoutRole = $this->connection();
        $this->scope($withoutRole, $company, null);
        self::assertSame(0, $withoutRole->query('SELECT count(*) FROM cns_objects')->fetchColumn());
        foreach (['', 'unrecognized_role'] as $role) {
            $this->scope($db, $company, $role);
            self::assertSame(0, $db->query('SELECT count(*) FROM cns_objects')->fetchColumn());
            $this->rejects('42501', 'row-level security', fn () => $this->sql($db,
                "INSERT INTO cns_objects (company_id, code, name) VALUES (?, 'blocked', 'Blocked')", [$company]));
        }
        $this->scope($db, $company);
        $orders = [];
        foreach (['active', 'revoked', 'expired', 'foreign'] as $status) {
            $contractor = $status === 'foreign' ? $object : self::CONTRACTOR;
            $id = $this->sql($db, "INSERT INTO cns_object_work_orders (company_id,object_id,title,assignee_kind,contractor_crm_company_id)
                VALUES (?,?,?,'external_subcontractor',?) RETURNING id", [$company, $object, $status, $contractor])->fetchColumn();
            $orders[$status] = $id;
            $this->sql($db, 'INSERT INTO cns_subcontractor_access
                (company_id,object_id,work_order_id,contractor_crm_company_id,access_scope,granted_by,revoked_at,expires_at)
                VALUES (?,?,?,?,?,?,?,?)',
                [$company, $object, $id, $contractor, 'work_order_ks6a_log', self::ACCOUNT,
                    $status === 'revoked' ? '2025-01-01' : null, $status === 'expired' ? '2025-01-01' : null]);
        }

        $this->scope($db, $company, 'cns_subcontractor_viewer');
        self::assertSame([$orders['active']], $db->query('SELECT id FROM cns_object_work_orders')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(1, $db->query('SELECT count(*) FROM cns_subcontractor_access')->fetchColumn());
        self::assertSame(['id' => $object, 'name' => 'Project'],
            SubcontractorDtoStripper::object((array) $db->query('SELECT id,name,contract_amount_excl_vat_minor FROM cns_objects')->fetchObject()));
        foreach ($expected as $table) {
            self::assertSame(0, $db->exec('DELETE FROM '.$table), $table);
            if (!in_array($table, ['cns_objects','cns_object_work_orders','cns_subcontractor_access'], true)) {
                self::assertSame(0, $db->query('SELECT count(*) FROM '.$table)->fetchColumn(), $table);
            }
        }
        $record = "INSERT INTO cns_works (company_id,object_id,work_order_id,contractor_crm_company_id,work_date,executed_qty,qc_status)
            VALUES (?,?,?,?,CURRENT_DATE,1,?)";
        self::assertSame(1, $this->sql($db, $record, [$company, $object, $orders['active'], self::CONTRACTOR, 'logged'])->rowCount());
        $this->rejects('42501', 'row-level security', fn () =>
            $this->sql($db, $record, [$company, $object, $orders['active'], self::CONTRACTOR, 'verified_pto']));
        $this->rejects('42501', 'row-level security', fn () =>
            $this->sql($db, $record, [$company, $object, $orders['expired'], self::CONTRACTOR, 'logged']));
    }
}
