<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Quotas;

use Brick\Math\BigInteger;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Domain\QuotaMetrics;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class TarifflerCapacityQuotaHandler
{
    public const string ACQUIRE = 'acquire_capacity';
    public const string RELEASE = 'release_capacity';
    public const array METRICS = QuotaMetrics::CAPACITY_METRICS;

    public function __construct(
        private AuthorityVerifier $verifier,
        private UsageStore $usage,
        private QuotaStore $quotas,
        private CommandJournal $journal,
        private CentralDatabase $database,
        private StateMachineSqlGuard $guard,
    ) {}

    public static function identity(
        AccessQuery $query,
        Ref $source,
        string $key,
        string $pool,
        string $resource,
        ?string $allocation,
        mixed $amount,
    ): CommandIdentity {
        if (!in_array($query->featureKey, self::METRICS, true)) {
            throw new InvalidArgumentException('Invalid capacity metric.');
        }

        return CommandIdentity::fromPayload(
            $query->space,
            $source,
            $allocation === null ? self::ACQUIRE : self::RELEASE,
            $key,
            self::input($query, $pool, $resource, $allocation, $amount),
        );
    }

    public function change(
        PostgresConnection $db,
        CommandIdentity $identity,
        AccessQuery $query,
        string $pool,
        string $resource,
        ?string $allocation,
        mixed $amount,
        DeadlineClock $deadline,
    ): CommandReceipt {
        if (CentralConnection::database() !== $db || $db->transactionLevel() !== 0 || !in_array($query->featureKey, self::METRICS, true)) {
            throw new WireError('control_plane_unavailable', 503, 'Capacity changes require the verified control connection in Tx0.', true);
        }
        $input = self::input($query, $pool, $resource, $allocation, $amount);
        $action = $allocation === null ? self::ACQUIRE : self::RELEASE;
        $deadline->statementTimeoutMs();
        $proof = $this->usage->authorizeRevision($this->verifier, $identity, $query, $action, $input);
        if ($proof instanceof CommandReceipt) {
            return $proof;
        }

        return $db->transaction(function () use ($db, $identity, $query, $proof, $input, $deadline): CommandReceipt {
            $db->selectOne("SELECT pg_catalog.set_config('statement_timeout', ?, true)", [$deadline->statementTimeoutMs().'ms'], false);
            if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 6051))',
                [$identity->space->externalId.':capacity:'.$identity->source->key().':'.$identity->operationKey], false) !== true) {
                throw new WireError('command_in_progress', 409, 'The capacity command is in progress.', true, 1);
            }

            return $this->journal->runInTransaction($db, $identity, function (PostgresConnection $tx) use (
                $identity, $query, $proof, $input, $deadline,
            ): CommandEffect {
                $this->quotas->policyEpoch($tx, $identity->space->externalId, lock: true);
                if ($this->usage->checkProof($tx, $identity, $query, $proof, lock: true) !== null) {
                    throw new WireError('entitlement_unverifiable', 403, 'Capacity authority has changed.');
                }
                $result = $this->changeLocked($tx, $identity, $query, $input);
                $deadline->statementTimeoutMs();
                if ($this->usage->checkProof($tx, $identity, $query, $proof) !== null) {
                    throw new WireError('entitlement_unverifiable', 403, 'Capacity authority expired.');
                }

                return $result;
            });
        });
    }

    /** @return array<string, mixed> */
    private static function input(AccessQuery $query, string $pool, string $resource, ?string $allocation, mixed $amount): array
    {
        if ($allocation === null && (!is_string($amount) || preg_match('/\A[1-9][0-9]{0,37}\z/', $amount) !== 1)
            || $allocation !== null && $amount !== null) {
            throw new InvalidArgumentException('Capacity acquisition requires an unsigned nonzero decimal string.');
        }

        return UsageStore::context($query) + [
            'pool_id' => UsageStore::uuid($pool),
            'resource_id' => UsageStore::uuid($resource),
            'allocation_ref' => $allocation === null ? null : UsageStore::uuid($allocation),
            'amount_minor' => $amount,
        ];
    }

    /** @param array<string, mixed> $input */
    private function changeLocked(PostgresConnection $db, CommandIdentity $identity, AccessQuery $query, array $input): CommandEffect
    {
        $space = $identity->space->externalId;
        $pool = $input['pool_id'];
        // Lock the pool after the space and authority heads.
        $balance = $this->quotas->lockPools($db, $space, [$pool])[$pool] ?? null;
        if ($balance === null || $balance->mode !== PoolMode::Capacity->value || $balance->granted === null
            || !TarifflerSeatOccupancyHandler::poolMatches($db, $space, $query->beneficiary, $query->featureKey, $pool, PoolMode::Capacity)) {
            return UsageStore::reject('capacity_pool_unavailable');
        }

        $holder = (new Ref('flexcrm', $query->featureKey, $input['resource_id']))->key();
        $rows = $this->usage->table($db, 'entitlements.trf_capacity_allocations', $space)
            ->where('pool_id', $pool)->where('holder_ref', $holder);
        $id = $input['allocation_ref'];
        if ($id === null) {
            if ((clone $rows)->where('state', 'held')->exists()) {
                return UsageStore::reject('capacity_already_allocated');
            }
            $amount = BigInteger::of($input['amount_minor']);
            if ($amount->plus($balance->held)->plus($balance->used)->isGreaterThan($balance->granted)) {
                return UsageStore::reject('capacity_exhausted');
            }
            $id = $db->table('entitlements.trf_capacity_allocations')->insertGetId([
                'space_id' => $space, 'pool_id' => $pool, 'holder_ref' => $holder,
                'operation_key' => $identity->operationKey, 'amount_minor' => (string) $amount, 'state' => 'held',
            ]);
            $delta = $amount;
        } else {
            $allocation = (clone $rows)->where('id', $id)->first();
            if ($allocation === null) {
                return UsageStore::reject('capacity_allocation_unavailable');
            }
            if ($allocation->state === 'released') {
                return new CommandEffect(ref: $id);
            }
            $this->database->assertControlPlaneTransaction($db);
            $release = $rows->where('id', $id)->where('state', 'held')->where('version', $allocation->version);
            $updated = $this->guard->runGuarded(
                'tariffler.release_capacity',
                ['entitlements.trf_capacity_allocations'],
                static fn (): int => $release->update([
                    'state' => 'released', 'released_operation_key' => $identity->operationKey,
                    'released_at' => $db->raw('pg_catalog.clock_timestamp()'), 'version' => $db->raw('version + 1'),
                ]),
                $db,
            );
            if ($updated !== 1) {
                throw new WireError('command_in_progress', 409, 'The capacity allocation changed before release.', true, 1);
            }
            $delta = BigInteger::of($allocation->amount_minor)->negated();
        }

        $this->quotas->movement($db, [
            'space_id' => $space, 'pool_id' => $pool, 'kind' => $identity->kind,
            'effect_key' => $identity->kind.':'.$id, 'source_ref' => $identity->source->key(), 'delta_used' => (string) $delta,
        ]);
        $this->quotas->query($db, 'trf_pool_balances', $space)->where('pool_id', $pool)->update([
            'used' => (string) BigInteger::of($balance->used)->plus($delta),
        ]);

        return new CommandEffect(ref: $id);
    }
}
