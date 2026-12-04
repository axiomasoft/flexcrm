<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Services;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * 4-Vector Permission Version (`pv`) service for hybrid Principal-Group URN ACL fencing (`CF-16`).
 *
 * Vector coordinates:
 * 1. `rev_epoch`: Identity / credential revocation epoch
 * 2. `role_epoch`: Active role & org-structure epoch
 * 3. `seat_policy_epoch`: AppSeat / tariff policy epoch
 * 4. `acl_epoch`: Resource / entity mirror ACL epoch (`acl_seq`)
 */
final readonly class FourVectorPermissionVersionService
{
    public const string PRINCIPAL_SYNC_CHANNEL = 'acl:principal:sync';
    public const string EFFECTIVE_PERMISSIONS_EVENT = 'files.acl.effective_permissions_changed.v1';
    public const int WS_DISCONNECT_SLA_MS = 200;

    /**
     * @param ?Closure(string, array<string, mixed>): void $redisPublisher
     * @param ?Closure(string, array<string, mixed>): void $outboxPublisher
     * @param ?Closure(string, string, list<string>, array<string, int>): void $wsDisconnectHandler
     * @param ?Closure(): bool $isTransactionOpen
     */
    public function __construct(
        private ?Closure $redisPublisher = null,
        private ?Closure $outboxPublisher = null,
        private ?Closure $wsDisconnectHandler = null,
        private ?Closure $isTransactionOpen = null,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /**
     * Computes a deterministic 4-vector permission version from verified epochs and OperationContext.
     *
     * @return array{rev_epoch: int, role_epoch: int, seat_policy_epoch: int, acl_epoch: int}
     */
    #[\NoDiscard]
    public function computeVector(
        int $revEpoch,
        int $roleEpoch,
        int $seatPolicyEpoch,
        int $aclEpoch,
        ?OperationContext $ctx = null,
    ): array {
        $effectiveSeatPolicy = $ctx !== null ? max($seatPolicyEpoch, $ctx->policyEpoch) : $seatPolicyEpoch;

        foreach ([$revEpoch, $roleEpoch, $effectiveSeatPolicy, $aclEpoch] as $coordinate) {
            if ($coordinate < 0) {
                throw DocumentVaultProblems::fromCode(
                    'invalid_permission_vector',
                    422,
                    detail: 'All 4-vector permission version coordinates must be >= 0.',
                );
            }
        }

        return [
            'rev_epoch' => $revEpoch,
            'role_epoch' => $roleEpoch,
            'seat_policy_epoch' => $effectiveSeatPolicy,
            'acl_epoch' => $aclEpoch,
        ];
    }

    /**
     * Maps the DocumentVault 4-vector into the Vaulter Hocuspocus 4-coordinate shape (`drive/node/subject/global`).
     *
     * @param array{rev_epoch: int, role_epoch: int, seat_policy_epoch: int, acl_epoch: int} $vector
     * @return array{drive: int, node: int, subject: int, global: int}
     */
    #[\NoDiscard]
    public function toCollabVector(array $vector, int $driveEpoch = 1): array
    {
        return [
            'drive' => max(1, $driveEpoch),
            'node' => max(1, $vector['acl_epoch']),
            'subject' => max(1, $vector['rev_epoch'] + $vector['role_epoch']),
            'global' => max(1, $vector['seat_policy_epoch']),
        ];
    }

    /**
     * @param array{rev_epoch: int, role_epoch: int, seat_policy_epoch: int, acl_epoch: int} $vector
     */
    #[\NoDiscard]
    public function vectorDigest(array $vector): string
    {
        return hash('sha256', $this->jcs->canonicalizeValue($vector));
    }

    /**
     * Fails closed with HTTP 409 (`files.stale_permission_version`) if any coordinate drifted.
     *
     * @param array{rev_epoch: int, role_epoch: int, seat_policy_epoch: int, acl_epoch: int} $expected
     * @param array{rev_epoch: int, role_epoch: int, seat_policy_epoch: int, acl_epoch: int} $current
     */
    public function assertCurrent(array $expected, array $current): void
    {
        if ($expected !== $current) {
            throw DocumentVaultProblems::fromCode(
                'stale_permission_version',
                409,
                detail: '4-vector permission version fence mismatch (STALE_PERMISSION_VERSION).',
            );
        }
    }

    /**
     * Bumps the targeted 4-vector coordinate, publishes compact delta to `acl:principal:sync`,
     * emits `files.acl.effective_permissions_changed.v1`, and triggers WS disconnect within `< 200ms`.
     *
     * @param array{rev_epoch: int, role_epoch: int, seat_policy_epoch: int, acl_epoch: int} $currentVector
     * @param list<string> $revokedUserIds
     * @param list<string> $principalUrns
     * @return array{
     *   vector: array{rev_epoch: int, role_epoch: int, seat_policy_epoch: int, acl_epoch: int},
     *   digest: string,
     *   outbox_event: string,
     *   channel: string,
     *   elapsed_ms: int,
     * }
     */
    #[\NoDiscard]
    public function bumpAndNotify(
        string $accountId,
        string $companyId,
        string $coordinate,
        array $currentVector,
        array $revokedUserIds = [],
        array $principalUrns = [],
        ?string $entityType = null,
        ?string $entityId = null,
        ?int $aclVersion = null,
    ): array {
        $startNs = (int) hrtime(true);
        if ($this->isTransactionOpen !== null && ($this->isTransactionOpen)()) {
            throw DocumentVaultProblems::fromCode(
                'transaction_active_during_io',
                503,
                retryable: true,
                detail: 'S04 violation: Redis/WS permission fence broadcast requires zero open DB transactions.',
            );
        }

        if (! array_key_exists($coordinate, $currentVector)) {
            throw DocumentVaultProblems::fromCode('invalid_permission_vector', 422, detail: sprintf('Unknown vector coordinate "%s".', $coordinate));
        }

        $nextVector = $currentVector;
        $nextVector[$coordinate] = $currentVector[$coordinate] + 1;
        $digest = $this->vectorDigest($nextVector);

        $delta = [
            'account_id' => $accountId,
            'company_id' => $companyId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'acl_version' => $aclVersion,
            'principal_urns' => array_values(array_unique($principalUrns)),
            'revoked_user_ids' => array_values(array_unique($revokedUserIds)),
            'pv' => $nextVector,
            'pv_digest' => $digest,
        ];

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)(self::EFFECTIVE_PERMISSIONS_EVENT, $delta);
        }

        if ($this->redisPublisher !== null) {
            ($this->redisPublisher)(self::PRINCIPAL_SYNC_CHANNEL, $delta);
        }

        if ($revokedUserIds !== [] && $this->wsDisconnectHandler !== null) {
            ($this->wsDisconnectHandler)($accountId, $companyId, array_values(array_unique($revokedUserIds)), $nextVector);
        }

        $elapsedMs = intdiv(max(0, (int) hrtime(true) - $startNs), 1_000_000);

        return [
            'vector' => $nextVector,
            'digest' => $digest,
            'outbox_event' => self::EFFECTIVE_PERMISSIONS_EVENT,
            'channel' => self::PRINCIPAL_SYNC_CHANNEL,
            'elapsed_ms' => $elapsedMs,
        ];
    }
}
