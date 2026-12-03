<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use FlexCrm\Modules\Identity\Contracts\RevocationProof;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Throwable;

final class RedisRevocation implements RevocationProof
{
    private const UPSERT_EPOCH_LUA = <<<'LUA'
        local seen = redis.call('GET', KEYS[1])
        if not seen or #seen < #ARGV[1] or (#seen == #ARGV[1] and seen < ARGV[1]) then
            redis.call('SET', KEYS[1], ARGV[1])
            redis.call('PUBLISH', ARGV[2], ARGV[3])
        end
        return 1
        LUA;

    public function verify(array $epochs): void
    {
        if (app()->environment('testing') && config('auth_idp.online_identity_proof') === false) {
            return;
        }
        try {
            $redis = Redis::connection('redis-central');
            if ($epochs === []) {
                if (!$redis->ping()) {
                    throw new RuntimeException('Redis proof ping failed.');
                }

                return;
            }
            $values = $redis->mget(array_map(static fn (string $key): string => 'cp:'.$key, array_keys($epochs)));
            if (!is_array($values) || count($values) !== count($epochs)) {
                throw new RuntimeException('Incomplete revocation proof.');
            }
            foreach (array_values($epochs) as $index => $expected) {
                $current = $values[$index];
                if ($current === null || $current === false) {
                    continue;
                }
                if (!is_string($current) || preg_match('/\A(?:0|[1-9][0-9]{0,15})\z/', $current) !== 1
                    || (int) $current > 9007199254740991) {
                    throw new RuntimeException('Invalid revocation epoch.');
                }
                if ((int) $current > $expected) {
                    throw IdentityProblems::forCode('identity_revoked', 401);
                }
            }
        } catch (DomainProblem $problem) {
            throw $problem;
        } catch (Throwable) {
            throw IdentityProblems::forCode('identity_proof_unavailable', 503);
        }
    }

    public function syncIdentityEpoch(string $key, int $epoch): void
    {
        $redis = Redis::connection('redis-central');
        $redis->eval(
            self::UPSERT_EPOCH_LUA,
            1,
            'cp:'.$key,
            (string) $epoch,
            'cp:identity:revocations',
            json_encode(['key' => 'cp:'.$key, 'epoch' => $epoch], JSON_THROW_ON_ERROR),
        );
    }

    public function afterCommit(Connection $db, string $key, int $epoch): void
    {
        $db->afterCommit(function () use ($key, $epoch): void {
            try {
                $this->syncIdentityEpoch($key, $epoch);
            } catch (Throwable $error) {
                report($error);
            }
        });
    }

    /**
     * Monotonically reconcile central revocation epochs and unexpired revoked PATs
     * from PostgreSQL into Redis so transient post-commit Redis failures self-heal.
     */
    public function reconcilePending(Connection $db, int $limit = 500): int
    {
        $synced = 0;
        $rows = $db->table('identity.cp_revocation_epochs')
            ->orderByDesc('updated_at')
            ->limit($limit)
            ->get(['scope_type', 'identity_id', 'account_id', 'epoch']);

        foreach ($rows as $row) {
            $key = match ($row->scope_type) {
                'global_identity' => 'rev:global:'.$row->identity_id,
                'account_member' => 'rev:acc:'.$row->account_id.':'.$row->identity_id,
                default => null,
            };
            if ($key !== null) {
                $this->syncIdentityEpoch($key, (int) $row->epoch);
                ++$synced;
            }
        }

        $revokedPats = $db->table('identity.cp_identities_pat')
            ->whereNotNull('revoked_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('revoked_at')
            ->limit($limit)
            ->get(['id']);

        foreach ($revokedPats as $pat) {
            $this->syncIdentityEpoch('rev:pat:'.$pat->id, 1);
            ++$synced;
        }

        return $synced;
    }
}
