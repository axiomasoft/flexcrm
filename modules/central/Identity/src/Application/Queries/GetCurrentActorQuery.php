<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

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

        $record = $this->identities->findActiveById($ctx->actorUserId->value);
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
            userUuid: $ctx->actorUserId->value,
            email: $email,
            displayName: $in->includeProfileDetails ? $name : '',
            companyMode: $ctx->companyMode,
            availableCompanies: $ctx->visibleCompanyIds,
            licensedSlots: $ctx->licensedAppSlots,
        );
    }
}
