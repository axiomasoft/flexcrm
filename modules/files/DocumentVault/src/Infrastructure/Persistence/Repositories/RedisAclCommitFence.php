<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\DocumentVault\Domain\Acl\AclCommitFence;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;
use Vaulter\Database\WaitForLsn;

final readonly class RedisAclCommitFence implements AclCommitFence
{
    public function __construct(private DatabaseManager $database, private Factory $redis, private WaitForLsn $wait) {}

    public function publish(string $company, string $user): void
    {
        $primary = $this->database->connection('pgsql');
        if ($primary->transactionLevel() !== 0) {
            throw new LogicException('ACL commit fences are published after commit.');
        }
        $lsn = $primary->scalar('SELECT pg_catalog.pg_current_wal_insert_lsn()::text', [], false);
        if (!self::valid($lsn)) {
            throw new LogicException('Primary returned an invalid WAL location.');
        }

        $this->redis->connection()->setex(self::key($company, $user), 15, $lsn);
    }

    public function canRead(Connection $standby, string $company, string $user): bool
    {
        if ($this->database->connection('pgsql')->transactionLevel() !== 0 || $standby->transactionLevel() !== 0
            || $standby->getDriverName() !== 'pgsql') {
            return false;
        }
        try {
            $lsn = $this->redis->connection()->get(self::key($company, $user));
            if (!self::valid($lsn) || $standby->scalar('SELECT pg_catalog.pg_is_in_recovery()', [], false) !== true) {
                return false;
            }

            // Other actors can change this user's grants. Fence against the live
            // primary as well, so their commits cannot be hidden behind a cached LSN.
            $current = $this->database->connection('pgsql')->scalar('SELECT pg_catalog.pg_current_wal_insert_lsn()::text', [], false);
            if (!self::valid($current) || self::compare($current, $lsn) < 0) {
                return false;
            }

            return $this->wait->wait($standby, $current, 200);
        } catch (Throwable) {
            return false;
        }
    }

    public static function valid(mixed $lsn): bool
    {
        return is_string($lsn) && preg_match('~\A[0-9A-Fa-f]{1,8}/[0-9A-Fa-f]{1,8}\z~', $lsn) === 1;
    }

    private static function compare(string $left, string $right): int
    {
        [$leftHigh, $leftLow] = explode('/', $left);
        [$rightHigh, $rightLow] = explode('/', $right);

        return [hexdec($leftHigh), hexdec($leftLow)] <=> [hexdec($rightHigh), hexdec($rightLow)];
    }

    private static function key(string $company, string $user): string
    {
        if (!Str::isUuid($company) || !Str::isUuid($user)) {
            throw new InvalidArgumentException('ACL fences require a company and user UUID.');
        }

        return 'flexcrm:acl_lsn:'.$company.':'.$user;
    }
}
