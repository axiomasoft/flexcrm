<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use FlexChassis\Kernel\Identifiers\UuidV7;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Throwable;

require_once __DIR__.'/AccessSchemaAndTriggersTest.php';

#[Group('pg-integration')]
final class LastOwnerDeferredTriggerRaceTest extends AccessPostgresTestCase
{
    #[DataProvider('isolationLevels')]
    public function test_concurrent_revocations_leave_one_owner(bool $repeatable, string $rejection): void
    {
        $this->startPostgres();
        $this->seedRoles();
        $pdo = $this->pdo('crm_core_runtime');
        $this->beginScoped($pdo);
        $ownerRole = $this->ownerRole($pdo);
        $assignments = [
            $this->insertAssignment($pdo, self::COMPANY, UuidV7::generate(), $ownerRole),
            $this->insertAssignment($pdo, self::COMPANY, UuidV7::generate(), $ownerRole),
        ];
        $pdo->commit();
        unset($pdo);
        $this->disconnectApplication();

        $workers = [];
        $outcomes = [];
        try {
            foreach ($assignments as $assignment) {
                $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                self::assertIsArray($sockets);
                [$parent, $child] = $sockets;
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($parent);
                    foreach ($workers as $other) {
                        fclose($other);
                    }
                    $this->revokeInChild($child, $assignment, $repeatable);
                }
                fclose($child);
                if ($pid < 0) {
                    fclose($parent);
                    self::fail('Could not start an owner revocation transaction.');
                }
                stream_set_timeout($parent, 18);
                $workers[$pid] = $parent;
            }
            foreach ($workers as $socket) {
                self::assertSame("ready\n", fgets($socket));
            }
            foreach ($workers as $socket) {
                self::assertSame(1, fwrite($socket, 'c'));
            }
            foreach ($workers as $pid => $socket) {
                $outcome = fgets($socket);
                self::assertIsString($outcome);
                $outcomes[] = trim($outcome);
                fclose($socket);
                pcntl_waitpid($pid, $status);
                unset($workers[$pid]);
            }
        } finally {
            foreach ($workers as $pid => $socket) {
                fclose($socket);
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
        self::assertEqualsCanonicalizing(['committed', $rejection], $outcomes);

        $pdo = $this->pdo('crm_core_runtime');
        $this->beginScoped($pdo);
        try {
            self::assertSame(1, (int) self::execute($pdo, <<<'SQL'
                SELECT count(*) FROM access.acc_user_role_assignments WHERE company_id = ? AND role_id = ? AND revoked_at IS NULL
                SQL, [self::COMPANY, $ownerRole])->fetchColumn());
        } finally {
            $pdo->rollBack();
        }
    }

    public static function isolationLevels(): iterable
    {
        yield 'read committed' => [false, 'P0001 lockout_prevented.last_company_owner'];
        yield 'repeatable read' => [true, '40001'];
    }

    public function test_a_transaction_can_revoke_the_sole_owner_then_insert_a_successor(): void
    {
        $this->startPostgres();
        $this->seedRoles();
        $pdo = $this->pdo('crm_core_runtime');
        $this->beginScoped($pdo);
        $ownerRole = $this->ownerRole($pdo);
        $original = $this->insertAssignment($pdo, self::COMPANY, UuidV7::generate(), $ownerRole);
        $pdo->commit();

        $this->beginScoped($pdo);
        self::execute($pdo, 'UPDATE access.acc_user_role_assignments SET revoked_at = now() WHERE id = ?', [$original]);
        $successor = $this->insertAssignment($pdo, self::COMPANY, UuidV7::generate(), $ownerRole);
        $pdo->commit();

        $this->beginScoped($pdo);
        try {
            self::assertSame($successor, self::execute($pdo, <<<'SQL'
                SELECT id FROM access.acc_user_role_assignments WHERE company_id = ? AND role_id = ? AND revoked_at IS NULL
                SQL, [self::COMPANY, $ownerRole])->fetchColumn());
            self::expectSqlFailure($pdo, static function () use ($pdo, $successor): void {
                self::execute($pdo, "UPDATE access.acc_user_role_assignments SET expires_at = now() + interval '1 day' WHERE id = ?", [$successor]);
                $pdo->exec('SET CONSTRAINTS access.acc_ura_prevent_last_owner_trg IMMEDIATE');
            }, 'P0001', 'lockout_prevented.last_company_owner');
        } finally {
            $pdo->rollBack();
        }
    }

    private function ownerRole(PDO $pdo): string
    {
        return $pdo->query("SELECT id FROM access.acc_roles WHERE is_system AND code = 'company_owner'")->fetchColumn();
    }

    /** @param resource $socket */
    private function revokeInChild($socket, string $assignment, bool $repeatable): never
    {
        try {
            $pdo = $this->pdo('crm_core_runtime');
            $this->beginScoped($pdo, repeatable: $repeatable);
            self::assertSame(1, self::execute($pdo, 'UPDATE access.acc_user_role_assignments SET revoked_at = now() WHERE id = ?',
                [$assignment])->rowCount());
            fwrite($socket, "ready\n");
            stream_set_timeout($socket, 18);
            if (fread($socket, 1) !== 'c') {
                throw new RuntimeException('Owner race barrier closed.');
            }
            $pdo->commit();
            $result = 'committed';
        } catch (PDOException $error) {
            $result = $error->errorInfo[0] ?? $error->getCode();
            if ($result === 'P0001' && str_contains($error->getMessage(), 'lockout_prevented.last_company_owner')) {
                $result .= ' lockout_prevented.last_company_owner';
            }
        } catch (Throwable $error) {
            $result = 'worker error '.$error->getMessage();
        }
        fwrite($socket, $result."\n");
        fclose($socket);
        // Avoid running the parent's database cleanup or closing its inherited PDO socket.
        posix_kill(getmypid(), SIGKILL);
        exit(1);
    }
}
