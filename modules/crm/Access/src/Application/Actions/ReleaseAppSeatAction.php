<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Application\Services\TenantSeatCustodyCoordinator;
use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\AppSeatProjectionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ReleaseAppSeatInput
{
    public function __construct(
        public string $targetUserId,
        public string $slotKey,
        public ?string $installedAppId = null,
        public string $reason = 'admin_revoked',
        public bool $localSyncOnly = false,
    ) {}
}

final readonly class ReleaseAppSeatOutput
{
    public function __construct(
        public string $slotKey,
        public string $releasedUserId,
        public int $poolEpoch,
        public int $fallbackSessionsUpdated,
        public int $nullifiedSessionsCount,
        public ?string $evictedCacheKey,
    ) {}
}

#[Operation(
    id: 'access.seats.release_app_seat',
    mutation: true,
    idempotency: IdempotencyPolicy::OPTIONAL,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Synchronize AppSeat revocation in Tenant Plane, fallback active role sessions, and evict Redis app grant epoch.',
)]
#[ExposeWire(
    path: '/internal/v1/crm/access/release-app-seat',
    allowedCallers: ['central', 'crm'],
    mutation: true,
    method: HttpMethod::POST,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[RequiresPermission('org.seats.manage')]
final readonly class ReleaseAppSeatAction
{
    /**
     * @param ?Closure(string): void $redisKeyDeleter Deletes `{authz:<acc>}:app_grant_epoch:<installed_app_id>` outside DB TX (`S04`)
     */
    public function __construct(
        private AppSeatProjectionRepository $projections,
        private ActiveRoleSessionRepository $roleSessions,
        private RoleRepository $roles,
        private EpochFenceRepository $epochFence,
        private ?TenantSeatCustodyCoordinator $custodyCoordinator = null,
        private ?Closure $redisKeyDeleter = null,
    ) {}

    #[\NoDiscard]
    public static function appGrantEpochCacheKey(string $accountId, string $installedAppId): string
    {
        return sprintf('{authz:%s}:app_grant_epoch:%s', strtolower($accountId), strtolower($installedAppId));
    }

    #[\NoDiscard]
    public function execute(ReleaseAppSeatInput $in, OperationContext $ctx): ReleaseAppSeatOutput
    {
        $accountId = $ctx->accountId->value;
        $poolEpoch = 1;

        if (!$in->localSyncOnly && $this->custodyCoordinator !== null) {
            try {
                $coordinated = $this->custodyCoordinator->releaseAppSeat(
                    accountId: $accountId,
                    userId: $in->targetUserId,
                    appSlot: $in->slotKey,
                    reason: $in->reason,
                    operationId: $ctx->operationId->value,
                    policyEpoch: $ctx->policyEpoch,
                );
                $poolEpoch = $coordinated['pool_epoch'];
            } catch (DomainProblem $problem) {
                if ($problem->errorCode !== 'access.seat_wire_client_unconfigured') {
                    throw $problem;
                }
                $poolEpoch = $this->revokeLocalSeatProjection($accountId, $in->targetUserId, $in->slotKey);
            }
        } else {
            $poolEpoch = $this->revokeLocalSeatProjection($accountId, $in->targetUserId, $in->slotKey);
        }

        // Enforce SingleActiveRole seat-revocation fallback (`fallback_role_id` or `NULL` -> `403 access.active_role_seat_revoked`).
        [$fallbackUpdated, $nullifiedCount] = $this->fallbackOrNullifyAffectedSessions(
            $accountId,
            $in->targetUserId,
            $in->slotKey,
        );

        $this->epochFence->bumpAppSeatEpoch($accountId, $in->targetUserId);

        // Tx0-post (strictly outside DB TX per S04): evict `{authz:<acc>}:app_grant_epoch:<installed_app_id>`
        $evictedKey = null;
        if ($in->installedAppId !== null && $in->installedAppId !== '') {
            $evictedKey = self::appGrantEpochCacheKey($accountId, $in->installedAppId);
            if ($this->redisKeyDeleter !== null) {
                if ($this->projections->transactionLevel() !== 0) {
                    throw new DomainProblem(
                        category: ProblemCategory::Internal,
                        errorCode: 'access.external_io_in_transaction',
                        detail: 'S04 violation: Redis key eviction must run outside any DB transaction.',
                    );
                }
                ($this->redisKeyDeleter)($evictedKey);
            }
        }

        return new ReleaseAppSeatOutput(
            slotKey: $in->slotKey,
            releasedUserId: $in->targetUserId,
            poolEpoch: $poolEpoch,
            fallbackSessionsUpdated: $fallbackUpdated,
            nullifiedSessionsCount: $nullifiedCount,
            evictedCacheKey: $evictedKey,
        );
    }

    private function revokeLocalSeatProjection(string $accountId, string $userId, string $slotKey): int
    {
        $nowIso = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        $revoked = $this->projections->revokeAssignment($accountId, $userId, $slotKey, $nowIso);
        $cap = $this->projections->findPoolCap($accountId, $slotKey);

        return max($cap['pool_epoch'] ?? 1, $revoked['pool_epoch'] ?? 1);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function fallbackOrNullifyAffectedSessions(string $accountId, string $userId, string $revokedSlotKey): array
    {
        $fallbackUpdated = 0;
        $nullifiedCount = 0;
        $nowIso = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');

        foreach ($this->roleSessions->findActiveForUser($accountId, $userId) as $session) {
            $activeRoleId = $session['active_role_id'];
            if ($activeRoleId === null) {
                continue;
            }
            $activeRole = $this->roles->findById($accountId, $activeRoleId);
            if ($activeRole === null || $activeRole['required_app_slot'] !== $revokedSlotKey) {
                continue;
            }

            $nextRoleId = null;
            if ($session['fallback_role_id'] !== null) {
                $fallbackRole = $this->roles->findById($accountId, $session['fallback_role_id']);
                if ($fallbackRole !== null && !$fallbackRole['is_archived'] && $fallbackRole['required_app_slot'] !== $revokedSlotKey) {
                    $nextRoleId = $fallbackRole['id'];
                }
            }

            $this->roleSessions->upsertSession([
                'account_id' => $session['account_id'],
                'session_id' => $session['session_id'],
                'user_id' => $session['user_id'],
                'active_role_id' => $nextRoleId,
                'fallback_role_id' => $session['fallback_role_id'],
                'active_assignment_id' => $nextRoleId === null ? null : $session['active_assignment_id'],
                'bound_company_id' => $session['bound_company_id'],
                'role_epoch' => $session['role_epoch'] + 1,
                'updated_at' => $nowIso,
            ]);
            $this->epochFence->bumpRoleEpoch($accountId, $userId);

            if ($nextRoleId !== null) {
                ++$fallbackUpdated;
            } else {
                ++$nullifiedCount;
            }
        }

        return [$fallbackUpdated, $nullifiedCount];
    }
}
