<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\EntityDirectory\Application\Dto\EntityRelationDto;
use FlexCrm\Modules\EntityDirectory\Application\Services\EntityAuthorityService;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityRelationRepository;
use FlexCrm\Modules\EntityDirectory\Domain\Entities\EntityRelation;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Entity\EntityAccessRequestItem;
use Flex\Sdk\Entity\EntityRef;
use Flex\Sdk\Operations\OperationContext;
use Flex\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;

/**
 * Lists relations of an entity with dual-end ACL: a hidden anchor yields an empty list (indistinguishable from an
 * entity without relations) and edges whose opposite end is hidden are dropped.
 */
#[Operation(
    id: 'entities.relations.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 3000,
    summary: 'List relations of an entity (dual-end ACL via EntityAuthority).',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/entities/{entityType}/{entityId}/relations')]
#[ExposeWire(path: '/internal/v1/entities/relations/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'entities_list_related',
    description: 'List entities related to a CRM entity; only relations whose both ends are visible are returned.',
    readOnlyHint: true,
)]
#[RequiresPermission('entities.relation.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class ListEntityRelationsQuery
{
    private const int MAX_LIMIT = 100;

    public function __construct(
        private EntityRelationRepository $relations,
        private EntityAuthorityService $authority,
    ) {}

    #[\NoDiscard]
    public function execute(ListEntityRelationsInput $input, OperationContext $ctx): ListEntityRelationsOutput
    {
        if (! in_array($input->direction, [
            EntityRelationRepository::DIRECTION_OUTGOING,
            EntityRelationRepository::DIRECTION_INCOMING,
            EntityRelationRepository::DIRECTION_BOTH,
        ], true)) {
            throw self::invalid('direction must be outgoing, incoming or both.');
        }
        if ($input->limit < 1 || $input->limit > self::MAX_LIMIT) {
            throw self::invalid(sprintf('limit must be within 1..%d.', self::MAX_LIMIT));
        }
        $afterId = null;
        try {
            $anchor = EntityRef::of($input->entityType, $input->entityId);
            if ($input->afterId !== null) {
                $afterId = UuidV7::fromString($input->afterId)->value;
            }
        } catch (InvalidArgumentException $error) {
            throw self::invalid($error->getMessage());
        }
        $company = $ctx->activeScopeId?->value;
        if ($company === null) {
            return new ListEntityRelationsOutput([]);
        }

        [$anchorDecision] = $this->authority->resolveAccess([new EntityAccessRequestItem($anchor->type, $anchor->id)], $ctx);
        if (! $anchorDecision->visible) {
            return new ListEntityRelationsOutput([]);
        }

        $edges = array_map(
            static fn (array $record): EntityRelation => EntityRelation::fromRecord($record),
            $this->relations->listFor($company, $anchor, $input->direction, $input->limit, $afterId),
        );
        if ($edges === []) {
            return new ListEntityRelationsOutput([]);
        }

        $others = [];
        foreach ($edges as $edge) {
            $other = $edge->otherEnd($anchor);
            $others[$other->toUrn()] = new EntityAccessRequestItem($other->type, $other->id);
        }
        $visible = [];
        foreach (array_chunk(array_values($others), EntityAuthorityService::MAX_BATCH_ITEMS) as $chunk) {
            foreach ($this->authority->resolveAccess($chunk, $ctx) as $decision) {
                if ($decision->visible) {
                    $visible[(new EntityRef($decision->type, $decision->id))->toUrn()] = true;
                }
            }
        }

        $relations = [];
        foreach ($edges as $edge) {
            if (isset($visible[$edge->otherEnd($anchor)->toUrn()])) {
                $relations[] = EntityRelationDto::fromArray($edge->toArray());
            }
        }
        $last = $edges[array_key_last($edges)];

        return new ListEntityRelationsOutput($relations, count($edges) === $input->limit ? $last->id : null);
    }

    private static function invalid(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'entities.validation_failed',
            detail: $detail,
        );
    }
}
