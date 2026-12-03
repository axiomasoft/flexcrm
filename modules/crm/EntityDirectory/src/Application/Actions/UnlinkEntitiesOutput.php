<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Actions;

final readonly class UnlinkEntitiesOutput
{
    public function __construct(
        public string $relationId,
        public string $relationState,
        public bool $replayed = false,
    ) {}

    /**
     * @return array{relation_id: string, relation_state: string}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return ['relation_id' => $this->relationId, 'relation_state' => $this->relationState];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[\NoDiscard]
    public static function fromReplay(array $payload): self
    {
        return new self(
            relationId: is_string($payload['relation_id'] ?? null) ? $payload['relation_id'] : '',
            relationState: is_string($payload['relation_state'] ?? null) ? $payload['relation_state'] : 'archived',
            replayed: true,
        );
    }
}
