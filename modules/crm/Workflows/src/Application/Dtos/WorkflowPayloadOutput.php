<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class WorkflowPayloadOutput implements \JsonSerializable
{
    /**
     * @param array<array-key, mixed> $items
     */
    public function __construct(
        public array $items,
    ) {}

    /** @return array<array-key, mixed> */
    public function jsonSerialize(): array
    {
        return $this->items;
    }
}
