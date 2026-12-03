<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Dto;

final readonly class EntityRefDto
{
    public function __construct(
        public string $type,
        public string $id,
    ) {}

    /**
     * @return array{type: string, id: string}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return ['type' => $this->type, 'id' => $this->id];
    }
}
