<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\PolicyEpochDriftException;
use FlexChassis\Wire\Signing\WireContext;
use Illuminate\Database\ConnectionInterface;
use PDOException;
use RuntimeException;

final class PgAuditEpochFence
{
    public function assertCurrent(ConnectionInterface $db, WireContext $identity, AuditActiveSession $session,
        AuthzSnapshot $snapshot): void
    {
        if ($db->transactionLevel() !== 1 || $snapshot->activeRoleVersion < 1
            || $snapshot->activeRoleVersion !== $identity->roleRevision) {
            throw new PolicyEpochDriftException();
        }
        if (!$db->statement("SET LOCAL lock_timeout = '1ms'")) {
            throw new RuntimeException('Unable to bound the audit epoch lock wait.');
        }
        try {
            $row = $db->selectOne(<<<'SQL'
                SELECT access.verify_epoch_fence_v1('user', ?::uuid, ?::text, ?::text, ?::uuid,
                    ?::bigint, ?::bigint, ?::bigint) AS is_current
                SQL, [$identity->actorId, $session->key, $session->channel, $identity->activeRoleId,
                $snapshot->policyEpoch, $snapshot->accessEpoch, $snapshot->orgEpoch], false);
        } catch (PDOException $error) {
            $state = $error->errorInfo[0] ?? null;
            $detail = $error->errorInfo[2] ?? '';
            if ($state === '55P03' || ($state === 'P0001' && is_string($detail)
                && preg_match('/\AERROR:\s+(?:stale_authz_fence|authorization_stale_revoked)(?:[:\s]|\z)/', $detail) === 1)) {
                throw new PolicyEpochDriftException();
            }
            throw $error;
        }
        if ($row === null || !in_array($row->is_current ?? null, [true, ''], true)) {
            throw new PolicyEpochDriftException();
        }
    }
}
