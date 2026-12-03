<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Dtos;

final readonly class SheetPayloadOutput implements \JsonSerializable
{
    /**
     * @param array<array-key, mixed> $payload
     */
    public function __construct(
        public array $payload = [],
    ) {}

    /** @return array<array-key, mixed> */
    public function jsonSerialize(): array
    {
        return $this->payload;
    }
}
