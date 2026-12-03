<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Dto;

final readonly class EntityExistsItemDto
{
    public function __construct(
        public string $type,
        public string $id,
        public bool $exists,
    ) {}

    /**
     * @return array{type: string, id: string, exists: bool}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return ['type' => $this->type, 'id' => $this->id, 'exists' => $this->exists];
    }
}
