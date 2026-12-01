<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use Illuminate\Support\Str;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

#[Group('live-postgres')]
final class ConcurrentMoveAndHoldDeadlockTest extends TestCase
{
    public function testMoveAndHoldUseSeparatePostgresBackendsWithoutDeadlocking(): void
    {
        self::assertTrue(function_exists('pcntl_fork'), 'The lock test requires PCNTL.');
        $company = (string) Str::uuid7();
        $drive = (string) Str::uuid7();
        $root = (string) Str::uuid7();
        $destination = (string) Str::uuid7();
        $node = (string) Str::uuid7();
        $db = $this->begin($company);
        $db->prepare("INSERT INTO files.v_drives (id, tenant_id, owner_id, owner_type, profile, name, root_node_id)
            VALUES (?, ?, ?, 'org_company', 'company', 'Lock fixture', ?)")->execute([$drive, $company, $company, $root]);
        $insert = $db->prepare("INSERT INTO files.v_nodes (id, tenant_id, drive_id, parent_id, kind, profile, name, name_key)
            VALUES (?, ?, ?, ?, 'folder', 'company', ?, ?)");
        foreach ([$root => null, $destination => $root, $node => $root] as $id => $parent) {
            $insert->execute([$id, $company, $drive, $parent, $id, $id]);
        }
        $db->commit();
        unset($insert, $db);

        $channels = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($channels);
        [$move, $place] = $channels;
        stream_set_timeout($move, 8);
        stream_set_timeout($place, 8);
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            fclose($move);
            try {
                if (fgets($place) !== "tree\n") {
                    throw new RuntimeException('Move did not acquire the tree lock.');
                }
                $holdDb = $this->begin($company);
                $holdDb->prepare('SELECT id FROM files.v_drives WHERE id = ? FOR KEY SHARE')->execute([$drive]);
                fwrite($place, "drive\n");
                try {
                    $this->place($holdDb, $company, $drive, $node);
                    fwrite($place, "unexpected success\n");
                } catch (PDOException $failure) {
                    fwrite($place, $failure->getCode()."\n");
                } finally {
                    $holdDb->rollBack();
                }
                if (fgets($place) === "committed\n") {
                    $holdDb = $this->begin($company);
                    $this->place($holdDb, $company, $drive, $node);
                    $holdDb->commit();
                    fwrite($place, "placed\n");
                }
            } catch (Throwable $failure) {
                fwrite($place, $failure->getMessage()."\n");
            }
            fclose($place);
            // Avoid running PHPUnit's inherited shutdown handlers in the fork.
            pcntl_exec('/bin/true');
            exit(1);
        }

        fclose($place);
        $moveDb = $this->begin($company);
        try {
            $moveDb->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute(['vaulter:drives:'.$drive]);
            fwrite($move, "tree\n");
            self::assertSame("drive\n", fgets($move));

            // Vaulter's TreeLock-first writer is allowed to wait for the drive row.
            $moveDb->prepare('SELECT id FROM files.v_drives WHERE id = ? FOR UPDATE')->execute([$drive]);
            $moveDb->prepare('UPDATE files.v_nodes SET parent_id = ? WHERE id = ?')->execute([$destination, $node]);
            $moveDb->commit();

            self::assertSame("55P03\n", fgets($move));
            fwrite($move, "committed\n");
            self::assertSame("placed\n", fgets($move));
        } finally {
            if ($moveDb->inTransaction()) {
                $moveDb->rollBack();
            }
            fclose($move);
            pcntl_waitpid($pid, $status);
        }
        self::assertTrue(pcntl_wifexited($status));
        self::assertSame(0, pcntl_wexitstatus($status));
    }

    private function begin(string $company): PDO
    {
        $dsn = getenv('FILES_RLS_TEST_DSN') ?: throw new RuntimeException('An isolated PG 19 test DSN is required.');
        $password = getenv('FILES_RLS_TEST_PASSWORD') ?: throw new RuntimeException('A test runtime credential is required.');
        $db = new PDO($dsn, 'office_files_runtime', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertGreaterThanOrEqual(190000, (int) $db->query('SHOW server_version_num')->fetchColumn());
        self::assertFalse($db->query('SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user')->fetchColumn());
        $db->beginTransaction();
        $db->exec("SET LOCAL lock_timeout = '5s'");
        $db->prepare("SELECT set_config('flexcrm.company_id', ?, true), set_config('flexcrm.visible_company_ids', ?, true),
            set_config('vaulter.tenant_id', ?, true), set_config('flexcrm.actor_id', ?, true)")
            ->execute([$company, '{'.$company.'}', $company, FilesTestScope::ACTOR]);

        return $db;
    }

    private function place(PDO $db, string $company, string $drive, string $node): void
    {
        $db->prepare("INSERT INTO files.doc_legal_holds (company_id, drive_id, target_type, target_id, basis_code,
            reporting_year, retention_years, hold_until, placed_by_user_id)
            VALUES (?, ?, 'node', ?, 'fz402_art29', 2040, 5, '2046-01-01T00:00:00Z', ?)")
            ->execute([$company, $drive, $node, FilesTestScope::ACTOR]);
    }
}
