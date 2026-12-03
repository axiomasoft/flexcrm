<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Actions;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\EntityDirectory\Application\Services\EntityAuthorityService;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityRelationRepository;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\IdempotencyKeyStore;
use FlexCrm\Modules\EntityDirectory\Domain\Entities\EntityRelation;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Entity\EntityAccessRequestItem;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;

/**
 * Archives a relation edge and emits `core.entity.updated.v1` for both ends. The archive runs inside the tenant
 * transaction; when the source end is not linkable by the active role the problem rolls the archive (and its
 * outbox rows) back. A hidden or missing relation yields the same 404 (anti-oracle).
 */
#[Operation(
    id: 'entities.relations.unlink',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Archive a relation edge between two entities (JCS idempotency, core.entity.updated.v1).',
)]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/entities/relations/{relationId}')]
#[ExposeWire(path: '/internal/v1/entities/relations/unlink', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'entities_unlink_related',
    description: 'Remove a relation between two CRM entities; the source entity must be linkable by the active role.',
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresPermission('entities.relation.link')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class UnlinkEntitiesAction
{
    public function __construct(
        private EntityRelationRepository $relations,
        private EntityAuthorityService $authority,
        private IdempotencyKeyStore $idempotency,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(UnlinkEntitiesInput $input, OperationContext $ctx): UnlinkEntitiesOutput
    {
        $company = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'entities.active_company_required',
            detail: 'Unlinking entities requires an active company.',
        );
        try {
            $relationId = UuidV7::fromString($input->relationId)->value;
        } catch (InvalidArgumentException $error) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entities.validation_failed',
                detail: $error->getMessage(),
            );
        }

        $claimKey = $ctx->idempotencyKey;
        if ($claimKey !== null) {
            $hash = hash('sha256', $this->jcs->canonicalizeValue($input->canonicalRequest(), true));
            $claim = $this->idempotency->claim($ctx->accountId->value, $claimKey, $hash);
            if (! $claim['is_new']) {
                if ($claim['response_payload'] === null) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'entities.command_in_progress',
                        detail: 'A request with this idempotency key is still in progress.',
                        retryable: true,
                        retryAfterSeconds: 1,
                    );
                }

                return UnlinkEntitiesOutput::fromReplay($claim['response_payload']);
            }
        }

        $archived = $this->relations->unlink($company, $relationId, [
            'account_id' => $ctx->accountId->value,
            'company_id' => $company,
            'actor_id' => $ctx->actorUserId->value,
            'active_role_id' => $ctx->activeRoleId?->value,
            'traceparent' => $ctx->traceparent,
            'operation_id' => $ctx->operationId->value,
        ]);
        if ($archived === null) {
            throw self::notFound();
        }
        $relation = EntityRelation::fromRecord($archived);

        [$sourceDecision] = $this->authority->resolveAccess([
            new EntityAccessRequestItem($relation->source->type, $relation->source->id),
        ], $ctx);
        if (! $sourceDecision->visible) {
            throw self::notFound();
        }
        $mayUnlink = false;
        foreach (LinkEntitiesAction::LINK_ACTIONS as $action) {
            $mayUnlink = $mayUnlink || $sourceDecision->allows($action);
        }
        if (! $mayUnlink) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entities.relation_link_forbidden',
                detail: 'The active role may not unlink this entity.',
            );
        }

        $output = new UnlinkEntitiesOutput($relation->id, $relation->relationState);
        if ($claimKey !== null) {
            $this->idempotency->complete($ctx->accountId->value, $claimKey, 200, $output->toArray());
        }

        return $output;
    }

    private static function notFound(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'entities.relation_not_found',
            detail: 'The relation does not exist or is not accessible.',
        );
    }
}
