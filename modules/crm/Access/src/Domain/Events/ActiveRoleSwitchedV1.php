<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Events;

use InvalidArgumentException;

/**
 * Domain event emitted when a session switches its single active role (`|active_roles| = 1`) and bumps `role_epoch`.
 */
final readonly class ActiveRoleSwitchedV1
{
    public const string EVENT_TYPE = 'access.active_role.switched.v1';

    public function __construct(
        public string $accountId,
        public string $sessionId,
        public string $userId,
        public ?string $previousRoleId,
        public string $activeRoleId,
        public ?string $activeAssignmentId,
        public ?string $boundCompanyId,
        public int $roleEpoch,
        public string $occurredAt,
    ) {
        if ($accountId === '' || $sessionId === '' || $userId === '' || $activeRoleId === '') {
            throw new InvalidArgumentException('ActiveRoleSwitchedV1 requires non-empty accountId, sessionId, userId, and activeRoleId.');
        }

        if ($roleEpoch < 1) {
            throw new InvalidArgumentException('ActiveRoleSwitchedV1 roleEpoch must be >= 1.');
        }

        if (trim($occurredAt) === '') {
            throw new InvalidArgumentException('ActiveRoleSwitchedV1 requires non-empty occurredAt timestamp.');
        }
    }

    /**
     * @return array{
     *     event_type: string,
     *     account_id: string,
     *     session_id: string,
     *     user_id: string,
     *     previous_role_id: ?string,
     *     active_role_id: string,
     *     active_assignment_id: ?string,
     *     bound_company_id: ?string,
     *     role_epoch: int,
     *     occurred_at: string
     * }
     */
    public function toPayload(): array
    {
        return [
            'event_type' => self::EVENT_TYPE,
            'account_id' => $this->accountId,
            'session_id' => $this->sessionId,
            'user_id' => $this->userId,
            'previous_role_id' => $this->previousRoleId,
            'active_role_id' => $this->activeRoleId,
            'active_assignment_id' => $this->activeAssignmentId,
            'bound_company_id' => $this->boundCompanyId,
            'role_epoch' => $this->roleEpoch,
            'occurred_at' => $this->occurredAt,
        ];
    }
}
