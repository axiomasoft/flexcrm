<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\QueueContextBoundary;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\RuntimeServiceProvider;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use PDO;
use PHPUnit\Framework\TestCase;

final class ConnectionHygienePoisonTest extends TestCase
{
    public function testTransactionLeakPoisonsRootFrame(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))->method('transactionLevel')->willReturnOnConsecutiveCalls(0, 1);
        $database = $this->createStub(DatabaseManager::class);
        $database->method('getConnections')->willReturn(['tenant' => $connection]);

        $this->expectException(RuntimePoisonedException::class);
        $this->expectExceptionCode(75);
        (new ConnectionHygiene($database))->around(static fn (): string => 'frame');
    }

    public function testUntrackedPdoTransactionPoisonsRootFrame(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn(true);
        $connection = $this->createStub(Connection::class);
        $connection->method('transactionLevel')->willReturn(0);
        $connection->method('getRawPdo')->willReturn($pdo);
        $database = $this->createStub(DatabaseManager::class);
        $database->method('getConnections')->willReturn(['tenant' => $connection]);

        $this->expectException(RuntimePoisonedException::class);
        $this->expectExceptionCode(75);
        (new ConnectionHygiene($database))->assertIdle();
    }

    public function testResetsEveryLiveHandleAndPoisonOnFailure(): void
    {
        $pdo = $this->createStub(PDO::class);
        $statements = [];
        $pdo->method('exec')->willReturnCallback(static function (string $sql) use (&$statements): int|false {
            $statements[] = $sql;
            return count($statements) <= 1 ? 0 : false;
        });
        \FlexChassis\Kernel\Database\TenantSqlTransaction::markPoisoned($pdo);
        self::assertTrue(\FlexChassis\Kernel\Database\TenantSqlTransaction::isPoisoned($pdo));

        $connection = $this->createStub(Connection::class);
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('transactionLevel')->willReturn(0);
        $connection->method('getRawPdo')->willReturn($pdo);
        $connection->method('getRawReadPdo')->willReturn($pdo);
        $database = $this->createStub(DatabaseManager::class);
        $database->method('getConnections')->willReturn(['tenant' => $connection]);
        $hygiene = new ConnectionHygiene($database);
        $hygiene->resetAll();
        self::assertSame(['DISCARD ALL'], $statements);
        self::assertFalse(\FlexChassis\Kernel\Database\TenantSqlTransaction::isPoisoned($pdo));

        $this->expectException(RuntimePoisonedException::class);
        $this->expectExceptionCode(75);
        $hygiene->resetAll();
    }

    public function testPoisonHandlerExits75(): void
    {
        $autoload = getenv('TEST_FRAMEWORK_AUTOLOAD') ?: dirname((new \ReflectionClass(DatabaseManager::class))->getFileName(), 6).'/autoload.php';
        $bootstrap = dirname(__DIR__, 2).'/src/bootstrap.php';
        $process = proc_open([PHP_BINARY, '-r', 'require $argv[1]; require $argv[2]; '.RuntimeServiceProvider::class.'::abortPoisoned(new '.RuntimePoisonedException::class.'("poison"));', $autoload, $bootstrap],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        fclose($pipes[1]);
        self::assertStringContainsString('poison', stream_get_contents($pipes[2]));
        fclose($pipes[2]);
        self::assertSame(75, proc_close($process));
    }

    public function testQueueContextBoundaryExits75WhenJobLeaksTransaction(): void
    {
        $autoload = getenv('TEST_FRAMEWORK_AUTOLOAD') ?: dirname((new \ReflectionClass(DatabaseManager::class))->getFileName(), 6).'/autoload.php';
        $bootstrap = dirname(__DIR__, 2).'/src/bootstrap.php';
        $secretsDir = sys_get_temp_dir().'/hygiene-secrets-'.bin2hex(random_bytes(8));
        mkdir($secretsDir, 0700);
        file_put_contents($secretsDir.'/queue-hmac.json', json_encode([
            'active' => 'v1', 'keys' => ['v1' => base64_encode(str_repeat('s', 32))],
        ], JSON_THROW_ON_ERROR));

        $script = <<<'PHP'
            require $argv[1];
            require $argv[2];
            $txLevel = 0;
            $conn = new class($txLevel) extends Illuminate\Database\Connection {
                public function __construct(private int &$level) {}
                public function transactionLevel(): int { return $this->level; }
                public function getDriverName(): string { return 'sqlite'; }
                public function getRawPdo(): ?PDO { return null; }
                public function getRawReadPdo(): ?PDO { return null; }
            };
            $db = new class($conn) extends Illuminate\Database\DatabaseManager {
                public function __construct(private Illuminate\Database\Connection $conn) {}
                public function getConnections(): array { return ['tenant' => $this->conn]; }
            };
            $hygiene = new FlexChassis\Runtime\ConnectionHygiene($db);
            $registry = new FlexChassis\Runtime\QueueRegistry(new FlexChassis\Runtime\FileSecrets($argv[3]), $hygiene);
            $registry->register('leak', static function () use (&$txLevel): void { $txLevel = 1; });
            $envelope = $registry->seal('leak', ['ok' => true]);
            (new FlexChassis\Runtime\QueueContextBoundary($registry, $hygiene))->run($envelope);
            PHP;

        try {
            $process = proc_open([PHP_BINARY, '-r', $script, $autoload, $bootstrap, $secretsDir],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            fclose($pipes[0]);
            fclose($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            self::assertSame(75, proc_close($process), $stderr);
            self::assertStringContainsString('Open transaction', $stderr);
        } finally {
            unlink($secretsDir.'/queue-hmac.json');
            rmdir($secretsDir);
        }
    }
}
