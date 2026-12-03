<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Entity\EntityRef;
use InvalidArgumentException;

/**
 * Edge of the polymorphic relation graph `entities.entity_relations` (ADR-N12).
 */
final readonly class EntityRelation
{
    public const string KIND_PATTERN = '/^[a-z][a-z0-9_]{1,63}$/D';

    public const string STATE_ACTIVE = 'active';

    public const string STATE_ARCHIVED = 'archived';

    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public EntityRef $source,
        public EntityRef $target,
        public string $relationKind,
        public array $metadata,
        public string $relationState,
        public string $createdByActorId,
        public string $createdAt,
    ) {
        if ($source->equals($target)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entities.relation_self_loop',
                detail: 'An entity cannot be related to itself.',
            );
        }
        if (preg_match(self::KIND_PATTERN, $relationKind) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entities.invalid_relation_kind',
                detail: sprintf('Relation kind "%s" must be lowercase snake_case (2..64 chars).', $relationKind),
            );
        }
        if (! in_array($relationState, [self::STATE_ACTIVE, self::STATE_ARCHIVED], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entities.invalid_relation_state',
                detail: sprintf('Relation state "%s" is unknown.', $relationState),
            );
        }
    }

    /**
     * @param array{
     *     id: string,
     *     company_id: string,
     *     source_type: string,
     *     source_id: string,
     *     target_type: string,
     *     target_id: string,
     *     relation_kind: string,
     *     metadata: array<string, mixed>,
     *     relation_state: string,
     *     created_by_actor_id: string,
     *     created_at: string
     * } $record
     */
    #[\NoDiscard]
    public static function fromRecord(array $record): self
    {
        try {
            $source = EntityRef::of($record['source_type'], $record['source_id']);
            $target = EntityRef::of($record['target_type'], $record['target_id']);
        } catch (InvalidArgumentException $error) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'entities.corrupt_relation_record',
                detail: $error->getMessage(),
            );
        }

        return new self(
            id: $record['id'],
            companyId: $record['company_id'],
            source: $source,
            target: $target,
            relationKind: $record['relation_kind'],
            metadata: $record['metadata'],
            relationState: $record['relation_state'],
            createdByActorId: $record['created_by_actor_id'],
            createdAt: $record['created_at'],
        );
    }

    /**
     * The opposite end of the edge as seen from the anchor entity.
     */
    #[\NoDiscard]
    public function otherEnd(EntityRef $anchor): EntityRef
    {
        return $this->source->equals($anchor) ? $this->target : $this->source;
    }

    #[\NoDiscard]
    public function isActive(): bool
    {
        return $this->relationState === self::STATE_ACTIVE;
    }

    /**
     * @return array{
     *     relation_id: string,
     *     source: array{type: string, id: string},
     *     target: array{type: string, id: string},
     *     relation_kind: string,
     *     metadata: array<string, mixed>,
     *     relation_state: string,
     *     created_at: string
     * }
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'relation_id' => $this->id,
            'source' => ['type' => $this->source->type->value, 'id' => $this->source->id->value],
            'target' => ['type' => $this->target->type->value, 'id' => $this->target->id->value],
            'relation_kind' => $this->relationKind,
            'metadata' => $this->metadata,
            'relation_state' => $this->relationState,
            'created_at' => $this->createdAt,
        ];
    }
}
