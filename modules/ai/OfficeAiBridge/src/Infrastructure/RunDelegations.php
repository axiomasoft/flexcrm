<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\OfficePrincipal;
use Illuminate\Database\Connection;
use InvalidArgumentException;

final readonly class RunDelegations
{
    public function __construct(private OfficeTransactions $transactions) {}

    public function issue(OfficePrincipal $principal, string $runId, string $kind, int $ttl, int $uses): string
    {
        if ($ttl < 1 || $ttl > 900 || $uses < 1 || $uses > 16) {
            throw new InvalidArgumentException('Invalid Office delegation bounds.');
        }
        $secret = random_bytes(32);
        $this->transactions->run($this->transactions->connection(), static fn (Connection $db) => $db->insert(<<<'SQL'
            INSERT INTO ai.v_ai_run_delegations
                (company_id, run_id, run_kind, actor_id, identity_id, active_role_id, policy_epoch, tariff_epoch,
                 allowed_tool_scope_hash, secret_sha256, max_uses, expires_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, decode(?, 'hex'), ?, now() + CAST(? AS int) * interval '1 second')
            SQL, [$principal->context->tenantId, $runId, $kind, $principal->scope->actorId, $principal->identityId,
                $principal->scope->activeRoleId, $principal->policyEpoch, $principal->tariffEpoch, $principal->toolScopeHash,
                hash('sha256', $secret), $uses, $ttl]), $principal->context->tenantId);

        return $secret;
    }

    /** The expired transition runs under the same lock as the credential check. */
    public function consume(OfficePrincipal $principal, string $runId, #[\SensitiveParameter] string $secret, callable $onExpired): string
    {
        return $this->transactions->run($this->transactions->connection(), static function (Connection $db) use ($principal, $runId, $secret, $onExpired): string {
            $row = $db->selectOne(<<<'SQL'
                SELECT *, encode(secret_sha256, 'hex') AS digest
                  FROM ai.v_ai_run_delegations WHERE company_id = ? AND run_id = ? FOR UPDATE
                SQL, [$principal->context->tenantId, $runId], false);
            if ($row === null || $row->revoked_at !== null || strlen($secret) !== 32
                || !hash_equals(hex2bin($row->digest), hash('sha256', $secret, true))
                || $row->actor_id !== $principal->scope->actorId || $row->identity_id !== $principal->identityId
                || $row->active_role_id !== $principal->scope->activeRoleId || (int) $row->policy_epoch !== $principal->policyEpoch
                || (int) $row->tariff_epoch !== $principal->tariffEpoch || !hash_equals($row->allowed_tool_scope_hash, $principal->toolScopeHash)) {
                return 'forbidden';
            }
            if ($db->scalar('SELECT CAST(? AS timestamptz) <= clock_timestamp()', [$row->expires_at], false) === true) {
                $onExpired($db);

                return 'expired';
            }
            if ((int) $row->uses_count >= (int) $row->max_uses) {
                return 'forbidden';
            }
            $db->update('UPDATE ai.v_ai_run_delegations SET uses_count = uses_count + 1 WHERE id = ?', [$row->id]);

            return 'accepted';
        }, $principal->context->tenantId);
    }

    public function revoke(string $runId): void
    {
        $this->transactions->run($this->transactions->connection(), static fn (Connection $db) => $db->update(
            'UPDATE ai.v_ai_run_delegations SET revoked_at = clock_timestamp() WHERE run_id = ? AND revoked_at IS NULL', [$runId],
        ));
    }
}
