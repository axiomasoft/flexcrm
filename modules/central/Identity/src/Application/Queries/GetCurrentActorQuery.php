<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Queries;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

final readonly class GetCurrentActorInput
{
    public function __construct(
        public bool $includeProfileDetails = true,
    ) {}
}

final readonly class GetCurrentActorOutput
{
    /**
     * @param list<string> $licensedSlots
     * @param list<string> $availableCompanies
     */
    public function __construct(
        public string $userUuid,
        public string $email,
        public string $displayName,
        public string $companyMode,
        public array $availableCompanies,
        public array $licensedSlots,
    ) {}
}

#[Operation(
    id: 'identity.profile.get_current',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Return verified identity profile metadata and licensed slot posture for the authenticated caller.',
)]
#[ExposeMcp(
    name: 'identity_get_current_actor',
    description: 'Read verified profile details, company visibility mode, and licensed slots for the current actor.',
    readOnlyHint: true,
)]
#[RequiresPermission('identity.profile.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class GetCurrentActorQuery
{
    public function __construct(
        private ?IdentityRepository $identities = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetCurrentActorInput $in, OperationContext $ctx): GetCurrentActorOutput
    {
        if ($this->identities === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'identity.repository_unbound',
                detail: 'Identity repository is not bound in the current runtime context.',
            );
        }

        $record = $this->identities->findActiveById($ctx->actorId->value);
        if ($record === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'identity.actor_not_found',
                detail: 'Authenticated identity profile could not be resolved.',
            );
        }

        $email = property_exists($record, 'email') && is_string($record->email) ? $record->email : '';
        $name = property_exists($record, 'name') && is_string($record->name) ? $record->name : '';

        return new GetCurrentActorOutput(
            userUuid: $ctx->actorId->value,
            email: $email,
            displayName: $in->includeProfileDetails ? $name : '',
            companyMode: $ctx->scopeMode,
            availableCompanies: $ctx->visibleScopeIds,
            licensedSlots: $ctx->licensedAppSlots,
        );
    }
}
