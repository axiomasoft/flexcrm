<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\TenantSqlGuard;
use Illuminate\Database\PostgresConnection;
use PDO;

require_once __DIR__.'/CrmSalesPostgresTestCase.php';

abstract class CrmTimelinePostgresTestCase extends CrmSalesPostgresTestCase
{
    /** @template T @param Closure(PostgresConnection, TenantSqlGuard): T $work @return T */
    protected function transaction(Closure $work): mixed
    {
        $pdo = self::runtime();
        $db = new PostgresConnection($pdo);
        $guard = new TenantSqlGuard();
        $scope = new ScopeContext('flexcrm', $this->account, 'fixture', $this->companyA, ScopeMode::Scoped,
            [$this->companyA], $this->actor, $this->actor, SchemaSearchPath::from(['crm', 'pg_temp']), scopeGucNoun: 'company');
        $db->beginTransaction();
        try {
            $this->scope($pdo, $this->companyA);

            return $guard->within($db, $scope, fn () => $work($db, $guard));
        } finally {
            $db->rollBack();
        }
    }

    /** @param Closure(PDO, int): string $work @return list<string> */
    protected function parallel(int $count, Closure $work): array
    {
        self::assertTrue(function_exists('pcntl_fork'), 'PCNTL is required for CRM concurrency tests.');
        $workers = [];
        for ($i = 0; $i < $count; $i++) {
            [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pid = pcntl_fork();
            self::assertGreaterThanOrEqual(0, $pid);
            if ($pid === 0) {
                fclose($parent);
                foreach ($workers as [$inherited]) {
                    fclose($inherited);
                }
                try {
                    $pdo = self::runtime();
                    fwrite($child, 'r');
                    if (fread($child, 1) !== 's') {
                        exit(2);
                    }
                    fwrite($child, $work($pdo, $i));
                    fclose($child);
                    exit(0);
                } catch (\Throwable $error) {
                    fwrite($child, $error::class.': '.$error->getMessage());
                    exit(1);
                }
            }
            fclose($child);
            stream_set_timeout($parent, 20);
            $workers[] = [$parent, $pid];
        }

        $results = [];
        try {
            foreach ($workers as [$socket]) {
                self::assertSame('r', fread($socket, 1), 'Worker readiness failed.');
            }
            foreach ($workers as [$socket]) {
                fwrite($socket, 's');
            }
            foreach ($workers as [$socket]) {
                $results[] = stream_get_contents($socket);
                self::assertNotSame('', $results[array_key_last($results)]);
            }
        } finally {
            foreach ($workers as [$socket, $pid]) {
                fclose($socket);
                pcntl_waitpid($pid, $status);
                self::assertSame(0, pcntl_wexitstatus($status), (string) end($results));
            }
        }

        return $results;
    }
}
