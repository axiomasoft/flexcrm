<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Support;

use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\MockObject\MockObject;
use stdClass;

final class ScriptedConnection
{
    public int $level = 0;
    public bool $lockAvailable = true;
    public bool $bindingOk = true;
    /** @var list<string> */
    public array $events = [];
    /** @var list<int> */
    public array $timeouts = [];
    public ?stdClass $record = null;
    public ?stdClass $concurrentRecord = null;
    public ?stdClass $insertConflict = null;

    public function __construct(ConnectionInterface&MockObject $db)
    {
        $db->method('transactionLevel')->willReturnCallback(fn (): int => $this->level);
        $db->method('beginTransaction')->willReturnCallback(function (): void {
            Assert::assertSame(0, $this->level);
            $this->events[] = 'begin';
            ++$this->level;
        });
        $db->method('commit')->willReturnCallback(function (): void {
            Assert::assertSame(1, $this->level);
            $this->events[] = 'commit';
            --$this->level;
        });
        $db->method('rollBack')->willReturnCallback(function (): void {
            Assert::assertSame(1, $this->level);
            $this->events[] = 'rollback';
            --$this->level;
        });
        $db->method('statement')->willReturnCallback(function (string $sql): bool {
            Assert::assertSame(1, $this->level);
            if (str_starts_with($sql, 'SET LOCAL statement_timeout = ')) {
                $timeout = (int) substr($sql, strlen('SET LOCAL statement_timeout = '));
                Assert::assertGreaterThanOrEqual(1, $timeout);
                $this->timeouts[] = $timeout;
                $this->events[] = 'timeout';
            } else {
                Assert::assertStringStartsWith('SET TRANSACTION ISOLATION LEVEL', $sql);
                $this->events[] = str_contains($sql, 'READ ONLY') ? 'read only' : 'read committed';
            }

            return true;
        });
        $db->method('selectOne')->willReturnCallback($this->query(...));
    }

    /** @param list<mixed> $bindings */
    private function query(string $sql, array $bindings, bool $useReadPdo): ?stdClass
    {
        Assert::assertSame(1, $this->level);
        Assert::assertFalse($useReadPdo);

        if (str_starts_with($sql, 'WITH binding AS')) {
            $this->events[] = 'scope';

            return (object) ['binding_ok' => $this->bindingOk, 'backend_pid' => 42];
        }
        if (str_contains($sql, 'pg_backend_pid')) {
            $this->events[] = 'same backend';

            return (object) ['backend_pid' => 42];
        }
        if (str_contains($sql, 'pg_try_advisory_xact_lock')) {
            Assert::assertStringContainsString('6051', $sql);
            $this->events[] = 'lock';

            return (object) ['acquired' => $this->lockAvailable];
        }
        if (str_starts_with($sql, 'SELECT input_hash')) {
            $this->events[] = 'observe';
            if (count(array_filter($this->events, static fn (string $e): bool => $e === 'observe')) > 1
                && $this->concurrentRecord !== null
            ) {
                return $this->concurrentRecord;
            }

            return $this->record;
        }

        Assert::assertStringContainsString('DO SELECT FOR NO KEY UPDATE', $sql);
        $this->events[] = 'remember';
        if ($this->insertConflict !== null) {
            return (object) [...(array) $this->insertConflict, 'inserted' => false];
        }

        return $this->record = (object) [
            'inserted' => true,
            'input_hash' => $bindings[4],
            'subject_hash' => $bindings[5],
            'response_status' => $bindings[6],
            'response_data' => $bindings[7],
            'response_revision' => $bindings[8],
        ];
    }
}
