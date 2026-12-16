<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Schema\AclProjectionSchema;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[Group('live-postgres')]
final class RuntimeProjectionAndLegalHoldRlsTest extends TestCase
{
    /** @param callable(PDO): void $work */
    private function runtime(callable $work): void
    {
        $dsn = getenv('FILES_RLS_TEST_DSN') ?: throw new RuntimeException('An isolated PG 19 test DSN is required.');
        $password = getenv('FILES_RLS_TEST_PASSWORD') ?: throw new RuntimeException('A test runtime credential is required.');
        $db = new PDO($dsn, 'office_files_runtime', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame('office_files_runtime', $db->query('SELECT current_user')->fetchColumn());
        self::assertSame(false, $db->query('SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user')->fetchColumn());
        self::assertGreaterThanOrEqual(190000, (int) $db->query('SHOW server_version_num')->fetchColumn());

        $db->beginTransaction();
        try {
            $work($db);
        } finally {
            $db->rollBack();
        }
    }

    private function establish(PDO $db, string $company): void
    {
        $bind = $db->prepare(<<<'SQL'
            SELECT pg_catalog.set_config('flexcrm.company_id', ?, true),
                   pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                   pg_catalog.set_config('vaulter.tenant_id', ?, true)
            SQL);
        $bind->execute([$company, '{'.$company.'}', $company]);
    }

    public function testRuntimeCannotMutateAnyAuthorizationProjection(): void
    {
        $this->runtime(function (PDO $db): void {
            $this->establish($db, FilesTestScope::COMPANY);
            // TRUNCATE and CREATE POLICY require physical tables, including after the v2 rename.
            foreach (AclProjectionSchema::TABLES as $table) {
                $physical = match ($table) {
                    'ref_org_members' => 'org_members_ref',
                    'crm_entity_acl_entries' => 'entity_acl_mirrors',
                    default => $table,
                };
                foreach ([
                    "INSERT INTO files.$table DEFAULT VALUES",
                    "UPDATE files.$table SET company_id = company_id WHERE false",
                    "DELETE FROM files.$table WHERE false",
                    "TRUNCATE files.$physical",
                ] as $sql) {
                    $this->reject($db, $sql, '42501');
                }
            }
        });
    }

    public function testOnlyTheBoundCompanyCanReadAllEightTables(): void
    {
        $this->runtime(function (PDO $db): void {
            $tables = array_fill_keys([...AclProjectionSchema::TABLES, 'doc_legal_holds'], 'company_id')
                + ['v_node_ancestors' => 'tenant_id'];
            foreach ([FilesTestScope::COMPANY, FilesTestScope::OTHER_COMPANY] as $company) {
                $this->establish($db, $company);
                foreach ($tables as $table => $column) {
                    $query = $db->prepare("SELECT count(*) FROM files.$table WHERE $column = ?");
                    $query->execute([FilesTestScope::COMPANY]);
                    $count = (int) $query->fetchColumn();
                    if ($company === FilesTestScope::COMPANY) {
                        self::assertGreaterThan(0, $count, 'The fixture needs an in-company row for '.$table);
                    } else {
                        self::assertSame(0, $count, $table);
                    }
                }
            }
        });
    }

    public function testRuntimeHasNoPhysicalOrEarlyReleasePath(): void
    {
        $this->runtime(function (PDO $db): void {
            $this->establish($db, FilesTestScope::COMPANY);
            $db->prepare("SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.actor_id', ?, true)")
                ->execute([FilesTestScope::COMPANY, FilesTestScope::ACTOR]);
            $hold = $db->query("SELECT id FROM files.doc_legal_holds WHERE released_at IS NULL
                AND basis_code = 'fz402_art29' AND hold_until > now() LIMIT 1")->fetchColumn();
            self::assertIsString($hold, 'This fixture requires an unexpired statutory hold.');
            $target = $db->quote($hold);
            foreach ([
                "DELETE FROM files.doc_legal_holds WHERE id = $target",
                'TRUNCATE files.document_legal_holds',
                "UPDATE files.doc_legal_holds SET released_at = now(), release_reason = 'unauthorized' WHERE id = $target",
                "UPDATE files.doc_legal_holds SET hold_until = hold_until - interval '1 day' WHERE id = $target",
                "SELECT files.release_expired_legal_hold_v1($target, '".FilesTestScope::ACTOR."', 'unauthorized early release')",
                "SELECT files.break_glass_release_legal_hold_v1($target, NULL, NULL, NULL, NULL, NULL)",
            ] as $sql) {
                $this->reject($db, $sql, '42501');
            }
            $extended = $db->query("SELECT (files.extend_legal_hold_v1($target, hold_until + interval '1 day',
                retention_years, '".FilesTestScope::ACTOR."')).hold_until > hold_until
                FROM files.doc_legal_holds WHERE id = $target")->fetchColumn();
            self::assertTrue($extended);
        });
    }

    public function testWormTriggerRejectsWritesToAnActualHold(): void
    {
        $dsn = getenv('FILES_RLS_TEST_DSN') ?: throw new RuntimeException('An isolated PG 19 test DSN is required.');
        $password = getenv('FILES_MIGRATOR_TEST_PASSWORD') ?: throw new RuntimeException('A test migrator credential is required.');
        $db = new PDO($dsn, 'office_files_migrator', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->beginTransaction();
        try {
            $db->exec('SET LOCAL ROLE office_files_owner');
            $this->establish($db, FilesTestScope::COMPANY);
            $hold = $db->query("SELECT id FROM files.doc_legal_holds WHERE released_at IS NULL
                AND basis_code = 'fz402_art29' AND hold_until > now() LIMIT 1")->fetchColumn();
            self::assertIsString($hold, 'This fixture requires an unexpired statutory hold.');
            $target = $db->quote($hold);
            // Admit test-only writes far enough to exercise the row trigger itself.
            $db->exec('GRANT UPDATE ON files.document_legal_holds TO office_files_owner');
            $db->exec("CREATE POLICY test_worm_delete ON files.document_legal_holds FOR DELETE TO office_files_owner
                USING (company_id = (SELECT current_setting('flexcrm.company_id')::uuid))");
            $this->reject($db, "DELETE FROM files.doc_legal_holds WHERE id = $target", '42501', 'Physical removal');
            foreach ([
                "target_type = CASE WHEN target_type = 'node' THEN 'file_revision' ELSE 'node' END",
                'target_id = pg_catalog.uuidv7()', 'drive_id = pg_catalog.uuidv7()',
                "basis_code = 'audit'", 'company_id = pg_catalog.uuidv7()',
            ] as $change) {
                $this->reject($db, "UPDATE files.doc_legal_holds SET $change WHERE id = $target", '42501', 'immutable');
            }
            $this->reject($db, "UPDATE files.doc_legal_holds SET hold_until = hold_until - interval '1 day' WHERE id = $target",
                '42501', 'cannot be shortened');
            $this->reject($db, "UPDATE files.doc_legal_holds SET released_at = now(), released_by_user_id = placed_by_user_id,
                release_reason = 'unauthorized early release' WHERE id = $target", '42501', 'dual-control');
        } finally {
            $db->rollBack();
        }
    }

    private function reject(PDO $db, string $sql, string $state, ?string $message = null): void
    {
        $db->exec('SAVEPOINT forbidden_write');
        try {
            $db->exec($sql);
            self::fail('PostgreSQL allowed a prohibited operation.');
        } catch (PDOException $failure) {
            self::assertSame($state, $failure->getCode(), $sql);
            if ($message !== null) {
                self::assertStringContainsString($message, $failure->getMessage());
            }
        } finally {
            $db->exec('ROLLBACK TO SAVEPOINT forbidden_write');
            $db->exec('RELEASE SAVEPOINT forbidden_write');
        }
    }
}
