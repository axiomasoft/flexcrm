<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Dto;

final readonly class EntitySummaryResultDto
{
    public function __construct(
        public string $type,
        public string $id,
        public string $kind,
        public bool $visible,
        public EntitySummaryCardDto|RedactedEntityBadgeDto|null $summary,
    ) {}

    /**
     * @return array{type: string, id: string, kind: string, visible: bool, summary: ?array<string, string|int|bool|null>}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'id' => $this->id,
            'kind' => $this->kind,
            'visible' => $this->visible,
            'summary' => $this->summary?->toArray(),
        ];
    }
}
