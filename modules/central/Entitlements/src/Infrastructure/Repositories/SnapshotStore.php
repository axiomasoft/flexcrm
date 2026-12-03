<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Repositories;

use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\Ed25519SnapshotSigner;
use DateTimeImmutable;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SignedSnapshot;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireIdentity;
use Illuminate\Database\PostgresConnection;
use LogicException;
use RuntimeException;
use stdClass;

final readonly class SnapshotStore
{
    public function __construct(private JcsCanonicalizer $jcs) {}

    public function activeKey(PostgresConnection $db): stdClass
    {
        $query = $db->table('entitlements.cp_signing_keys')->useWritePdo()
            ->where('purpose', 'entitlement_snapshot')->where('status', 'active')
            ->whereRaw('activated_at <= pg_catalog.now()')->whereNull('retired_at');

        return $query->first(['key_id', 'public_key_hex']) ?? throw new RuntimeException('No active entitlement signing key.');
    }

    public function nativeEpoch(PostgresConnection $db, string $space, bool $lock = false, bool $mutation = false): int
    {
        $query = $db->table('entitlements.trf_spaces')->useWritePdo()->where('id', $space);
        if ($lock) {
            $query->lock($mutation ? 'for no key update nowait' : 'for share nowait');
        }
        $row = $query->first(['policy_epoch']) ?? throw new RuntimeException('Tariff space is unavailable.');

        return (int) $row->policy_epoch;
    }

    public function latest(PostgresConnection $db, string $space, string $account, bool $includeRevoked = false): ?SignedSnapshot
    {
        $row = $db->table('entitlements.cp_entitlement_epoch_heads as head')->useWritePdo()
            ->join('entitlements.cp_entitlement_snapshots as snapshot', static function ($join): void {
                $join->on('snapshot.space_id', '=', 'head.space_id')
                    ->on('snapshot.account_id', '=', 'head.account_id')->on('snapshot.policy_epoch', '=', 'head.policy_epoch');
            })
            ->join('entitlements.cp_signing_keys as key', 'key.key_id', '=', 'snapshot.key_id')
            ->where('head.space_id', $space)->where('head.account_id', $account)
            ->when(!$includeRevoked, static fn ($query) => $query->whereIn('key.status', ['active', 'verify_only']))
            ->first([
                'snapshot.payload_jcs', 'snapshot.payload_sha256', 'snapshot.policy_epoch', 'snapshot.key_id',
                'snapshot.ed25519_sig', 'key.public_key_hex',
            ]);
        if ($row === null) {
            return null;
        }
        if (!hash_equals($row->payload_sha256, hash('sha256', $row->payload_jcs))
            || !sodium_crypto_sign_verify_detached(
                hex2bin($row->ed25519_sig),
                Ed25519SnapshotSigner::DOMAIN.$row->payload_jcs,
                hex2bin($row->public_key_hex),
            )) {
            throw new WireError('entitlement_unverifiable', 403, 'Persisted entitlement snapshot signature is invalid.');
        }

        $snapshot = new SignedSnapshot($row->payload_jcs, $row->ed25519_sig);
        $claims = $snapshot->claims();
        if ($claims->account_id !== $account || $claims->policy_epoch !== (int) $row->policy_epoch || $claims->key_id !== $row->key_id) {
            throw new WireError('entitlement_unverifiable', 403, 'Persisted entitlement snapshot binding is invalid.');
        }

        return $snapshot;
    }

    public function lockAccount(PostgresConnection $db, string $account, DeadlineClock|WireDeadlineBudget|null $deadline): void
    {
        if (!in_array($db->getConfig('username'), ['cp_runtime', 'cp_worker'], true) || $db->transactionLevel() === 0) {
            throw new LogicException('Entitlement materialization requires a central transaction.');
        }
        $db->selectOne("SELECT pg_catalog.set_config('statement_timeout', ?, true)", [(string) ($deadline?->statementTimeoutMs() ?? 2000)], false);
        $db->selectOne("SELECT pg_catalog.set_config('lock_timeout', '1ms', true)", [], false);
        if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 32148))', [$account], false) !== true) {
            throw new WireError('command_in_progress', 409, 'An entitlement command is in progress.', true);
        }
    }

    public function bump(PostgresConnection $db, string $space, string $account): int
    {
        $row = $db->selectOne(<<<'SQL'
            INSERT INTO entitlements.cp_entitlement_epoch_heads (space_id, account_id, policy_epoch)
            SELECT ?::uuid, a.id, CASE WHEN a.status = 'provisioning' THEN a.policy_epoch ELSE a.policy_epoch + 1 END
            FROM provisioning.cp_accounts AS a WHERE a.id = ?::uuid AND a.deleted_at IS NULL
            ON CONFLICT (space_id, account_id) DO UPDATE
            SET policy_epoch = cp_entitlement_epoch_heads.policy_epoch + 1, updated_at = pg_catalog.now()
            RETURNING policy_epoch
            SQL, [$space, $account], false);

        if ($row === null || (int) $row->policy_epoch > 9_007_199_254_740_991 || $db->table('provisioning.cp_accounts')->where('id', $account)->whereNull('deleted_at')
            ->where('policy_epoch', '<=', $row->policy_epoch)->update(['policy_epoch' => $row->policy_epoch]) !== 1) {
            throw new WireError('entitlement_unverifiable', 403, 'The entitlement epoch conflicts with the account.');
        }

        return (int) $row->policy_epoch;
    }

    /** @param list<string> $blocked */
    public function persist(
        PostgresConnection $db,
        string $space,
        SignedSnapshot $snapshot,
        array $blocked,
        ?SnapshotWireIdentity $command,
        bool $renewal = false,
    ): string {
        $claims = $snapshot->claims();
        $binding = ['space_id' => $space, 'account_id' => $claims->account_id, 'policy_epoch' => $claims->policy_epoch];
        $fields = [
            'payload_jcs' => $snapshot->payload, 'payload_sha256' => hash('sha256', $snapshot->payload), 'key_id' => $claims->key_id,
            'ed25519_sig' => $snapshot->signature, 'issued_at' => $claims->issued_at,
            'expires_at' => $claims->expires_at, 'stale_until' => $claims->read_stale_until,
        ];
        $query = $db->table('entitlements.cp_entitlement_snapshots');
        if (!$renewal) {
            $query->insert($binding + $fields);
        } elseif ($query->where($binding)->where('issued_at', '<', $claims->issued_at)
            ->whereRaw("payload_jcs::jsonb ->> 'policy_digest' = ?", [$claims->policy_digest])->update($fields) !== 1) {
            throw new WireError('command_in_progress', 409, 'The entitlement snapshot changed before renewal.', true);
        }

        return $this->enqueueSnapshot($db, $snapshot, $blocked, $command, $space);
    }

    /** @param list<string> $blocked */
    public function enqueueSnapshot(
        PostgresConnection $db,
        SignedSnapshot $snapshot,
        array $blocked,
        ?SnapshotWireIdentity $command,
        ?string $space = null,
    ): string {
        $claims = $snapshot->claims();
        $event = [
            'account_id' => $claims->account_id, 'policy_epoch' => $claims->policy_epoch, 'policy_digest' => $claims->policy_digest,
            'occurred_at' => $claims->issued_at, 'blocked_features' => $blocked,
        ];

        return $this->enqueue(
            $db,
            $event,
            $snapshot->envelope($this->jcs),
            (new DateTimeImmutable($claims->expires_at))->getTimestamp(),
            $command,
            $space,
        );
    }

    public function assertActiveBinding(PostgresConnection $db, WireCall $call, bool $lock = false): void
    {
        $this->assertActiveAccountRoute($db, $call->context->accountId, $call->context->incarnation, $lock);
    }

    public function assertActiveAccountRoute(PostgresConnection $db, string $accountId, string $incarnation, bool $lock = false): void
    {
        $query = $db->table('provisioning.cp_control_routes as r')->useWritePdo()
            ->join('provisioning.cp_accounts as a', 'a.id', '=', 'r.account_id')
            ->where('r.account_id', $accountId)->where('r.incarnation', $incarnation)
            ->where('r.route_state', 'active')->whereNull('a.deleted_at');
        if ($lock) {
            $query->lock('for share of r nowait');
        }
        if ($query->first(['a.id']) === null) {
            throw new WireError('invalid_tenant_binding', 403, 'Wire context does not match the active account route.');
        }
    }

    /** The outbox stores signed responses for replay and older unfinished slot intents for recovery. */
    public function wireIntent(PostgresConnection $db, string $account, SnapshotWireIdentity $command, bool $materialized = true): ?stdClass
    {
        $query = $db->table('entitlements.cp_entitlement_outbox')->useWritePdo()
            ->where('account_id', $account)->whereRaw("payload_json #>> '{command,operation}' = ?", [$command->operation])
            ->whereRaw("payload_json #>> '{command,idempotency_key}' = ?", [$command->key])
            ->whereRaw("payload_json #>> '{command,incarnation}' = ?", [$command->incarnation])
            ->whereRaw($materialized ? "payload_json ->> 'snapshot' IS NOT NULL" : "payload_json ->> 'snapshot' IS NULL");
        $row = $query->first(['payload_json']);
        if ($row === null) {
            return null;
        }
        $intent = json_decode($row->payload_json, false, flags: JSON_THROW_ON_ERROR);
        if (!hash_equals($intent->command->fingerprint, $command->fingerprint)) {
            throw new WireError('idempotency_payload_mismatch', 409, 'The entitlement idempotency key belongs to another input or caller.');
        }

        return $intent;
    }

    public function invalidate(
        PostgresConnection $db,
        string $space,
        string $account,
        DateTimeImmutable $now,
        ?SnapshotWireIdentity $command = null,
    ): string {
        return $this->enqueue($db, [
            'account_id' => $account, 'policy_epoch' => $this->bump($db, $space, $account), 'policy_digest' => null,
            'occurred_at' => $now->format(DATE_ATOM), 'blocked_features' => [],
        ], null, 0, $command, $space);
    }

    /** @param array<string, mixed> $event */
    private function enqueue(
        PostgresConnection $db,
        array $event,
        ?string $snapshot,
        int $expiry,
        ?SnapshotWireIdentity $command,
        ?string $space = null,
    ): string {
        $payload = [
            'event' => $event,
            'snapshot' => $snapshot,
            'expires_at_unix' => $expiry,
            'command' => $command?->fields(),
        ];
        if ($space !== null) {
            $payload['space_id'] = $space;
        }

        return $db->table('entitlements.cp_entitlement_outbox')->insertGetId([
            'account_id' => $event['account_id'],
            'policy_epoch' => $event['policy_epoch'],
            'severity' => $event['blocked_features'] === [] ? 'normal' : 'kill_switch',
            'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
    }
}
