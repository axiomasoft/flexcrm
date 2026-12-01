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
            foreach (AclProjectionSchema::TABLES as $table) {
                foreach ([
                    "INSERT INTO files.$table DEFAULT VALUES",
                    "UPDATE files.$table SET company_id = company_id WHERE false",
                    "DELETE FROM files.$table WHERE false",
                    "TRUNCATE files.$table",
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
            foreach ([
                'DELETE FROM files.doc_legal_holds WHERE false',
                'TRUNCATE files.doc_legal_holds',
                "UPDATE files.doc_legal_holds SET released_at = now(), release_reason = 'unauthorized' WHERE false",
                "UPDATE files.doc_legal_holds SET hold_until = hold_until - interval '1 day' WHERE false",
                'UPDATE files.doc_legal_holds SET drive_id = drive_id, target_id = target_id, basis_code = basis_code WHERE false',
            ] as $sql) {
                $this->reject($db, $sql, '42501');
            }
        });
    }

    private function reject(PDO $db, string $sql, string $state): void
    {
        $db->exec('SAVEPOINT forbidden_write');
        try {
            $db->exec($sql);
            self::fail('PostgreSQL allowed a prohibited operation.');
        } catch (PDOException $failure) {
            self::assertSame($state, $failure->getCode(), $sql);
        } finally {
            $db->exec('ROLLBACK TO SAVEPOINT forbidden_write');
            $db->exec('RELEASE SAVEPOINT forbidden_write');
        }
    }
}
