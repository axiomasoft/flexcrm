<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Actions;

final readonly class LinkEntitiesOutput
{
    /**
     * @param array{
     *     relation_id: string,
     *     source: array{type: string, id: string},
     *     target: array{type: string, id: string},
     *     relation_kind: string,
     *     metadata: array<string, mixed>,
     *     relation_state: string,
     *     created_at: string
     * } $relation
     */
    public function __construct(
        public array $relation,
        public bool $changed,
        public bool $replayed = false,
    ) {}

    /**
     * @return array{relation: array<string, mixed>, changed: bool}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return ['relation' => $this->relation, 'changed' => $this->changed];
    }

    /**
     * Rebuilds the cached response of an idempotent replay.
     *
     * @param array<string, mixed> $payload
     */
    #[\NoDiscard]
    public static function fromReplay(array $payload): self
    {
        /** @var array{relation_id: string, source: array{type: string, id: string}, target: array{type: string, id: string}, relation_kind: string, metadata: array<string, mixed>, relation_state: string, created_at: string} $relation */
        $relation = is_array($payload['relation'] ?? null) ? $payload['relation'] : [];

        return new self($relation, ($payload['changed'] ?? false) === true, replayed: true);
    }
}
