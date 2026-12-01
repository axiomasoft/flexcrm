<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Operations;

use FlexChassis\Kernel\Scope\ScopeContext;

/**
 * Immutable scenario execution context injected into every `*Action::execute()` and `*Query::execute()`.
 * Carries verified tenant/company/actor/active-role identity, epochs, and causality metadata.
 * Boundary fields NEVER come from user JSON payloads (enforced by RecursiveBoundarySchemaValidator S11/W9).
 */
final readonly class OperationContext
{
    /**
     * @param list<string> $licensedAppSlots Verified active `app:*` slots assigned to `$actorUserId`
     */
    public function __construct(
        public ScopeContext $scope,
        public string $accountId,
        public string $activeCompanyId,
        public string $actorUserId,
        public string $activeRoleId,
        public string $operationId,
        public ?string $idempotencyKey,
        public string $traceId,
        public string $correlationId,
        public int $causationDepth = 0,
        public array $licensedAppSlots = [],
        public bool $isAgentInvocation = false,
        public ?string $approvedHitlTicketId = null,
    ) {}
}
