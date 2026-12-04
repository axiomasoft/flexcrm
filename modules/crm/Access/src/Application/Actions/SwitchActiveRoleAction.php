<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\AppSeatProjectionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class SwitchActiveRoleInput
{
    public function __construct(
        public string $sessionId,
        public string $targetRoleId,
        public ?string $boundCompanyId = null,
    ) {}
}

final readonly class SwitchActiveRoleOutput
{
    public function __construct(
        public string $sessionId,
        public string $selectedRoleId,
        public ?string $previousRoleId,
        public int $roleEpoch,
        public string $emittedEventType,
    ) {}
}

#[Operation(
    id: 'access.session.switch_active_role',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Switch the actor single active role in the current session after verifying AppSeat ownership.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/access/session/switch-role')]
#[ExposeMcp(
    name: 'access_switch_active_role',
    description: 'Switch the actor single active role in the current session after verifying AppSeat ownership.',
    idempotentHint: true,
)]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
#[RequiresPermission('access.session.switch_role')]
final readonly class SwitchActiveRoleAction
{
    public const string EVENT_ACTIVE_ROLE_SWITCHED = 'access.active_role.switched.v1';

    /**
     * @param ?Closure(string, array<string, mixed>): void $eventPublisher Optional outbox event sink `(eventType, payload)`
     */
    public function __construct(
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
        private ActiveRoleSessionRepository $sessions,
        private EpochFenceRepository $epochFence,
        private ?AppSeatProjectionRepository $seatProjections = null,
        private ?SignedTariffGate $tariffGate = null,
        private ?Closure $eventPublisher = null,
    ) {}

    #[\NoDiscard]
    public function execute(SwitchActiveRoleInput $in, OperationContext $ctx): SwitchActiveRoleOutput
    {
        $accountId = $ctx->accountId->value;
        $actorId = $ctx->actorUserId->value;

        $targetRole = $this->roles->findById($accountId, $in->targetRoleId);
        if ($targetRole === null || $targetRole['is_archived']) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'access.role_not_found',
                detail: sprintf('Target role "%s" was not found or is archived.', $in->targetRoleId),
                context: ['role_id' => $in->targetRoleId],
            );
        }

        $matchingAssignments = $this->assignments->findActiveForUserAndRole($accountId, $actorId, $targetRole['id']);
        if ($matchingAssignments === []) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.role_not_assigned',
                detail: sprintf('Actor does not hold an active assignment to role "%s".', $targetRole['slug']),
                context: ['role_id' => $targetRole['id']],
            );
        }

        // Enforce personal AppSeat requirement before activating any app-scoped role (Contour 3 + Contour 5).
        $requiredSlot = $targetRole['required_app_slot'];
        if ($requiredSlot !== null && str_starts_with($requiredSlot, 'app:')) {
            $this->assertActorHoldsRequiredAppSeat($accountId, $actorId, $requiredSlot);
        }

        $existingSession = $this->sessions->findBySession($accountId, $in->sessionId);
        $previousRoleId = $existingSession['active_role_id'] ?? null;

        $boundCompany = $in->boundCompanyId ?? $ctx->activeCompanyId?->value;
        $updatedSession = $this->sessions->switchActiveRole(
            accountId: $accountId,
            sessionId: $in->sessionId,
            userId: $actorId,
            activeRoleId: $targetRole['id'],
            activeAssignmentId: $matchingAssignments[0]['id'],
            boundCompanyId: $boundCompany,
        );

        $newRoleEpoch = $this->epochFence->bumpRoleEpoch($accountId, $actorId);
        $effectiveEpoch = max($updatedSession['role_epoch'], $newRoleEpoch);

        if ($this->eventPublisher !== null) {
            ($this->eventPublisher)(self::EVENT_ACTIVE_ROLE_SWITCHED, [
                'account_id' => $accountId,
                'session_id' => $in->sessionId,
                'user_id' => $actorId,
                'previous_role_id' => $previousRoleId,
                'selected_role_id' => $targetRole['id'],
                'role_epoch' => $effectiveEpoch,
                'operation_id' => $ctx->operationId->value,
            ]);
        }

        return new SwitchActiveRoleOutput(
            sessionId: $in->sessionId,
            selectedRoleId: $targetRole['id'],
            previousRoleId: $previousRoleId,
            roleEpoch: $effectiveEpoch,
            emittedEventType: self::EVENT_ACTIVE_ROLE_SWITCHED,
        );
    }

    private function assertActorHoldsRequiredAppSeat(string $accountId, string $actorId, string $slotKey): void
    {
        if ($this->tariffGate !== null) {
            $decision = $this->tariffGate->requireAppSeat(
                accountId: $accountId,
                actorId: $actorId,
                appSlot: $slotKey,
                intent: SignedTariffGate::INTENT_READ,
            );
            if ($decision['allowed'] === true) {
                return;
            }
        }

        if ($this->seatProjections !== null) {
            $seat = $this->seatProjections->findLiveAssignment($accountId, $actorId, $slotKey);
            if ($seat !== null && in_array($seat['status'], ['active', 'read_only_excess'], true)) {
                return;
            }
        }

        throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'access.app_seat_required',
            detail: sprintf('Activating a role for slot "%s" requires a valid personal AppSeat.', $slotKey),
            context: ['slot_key' => $slotKey],
            httpStatusOverride: 403,
        );
    }
}
