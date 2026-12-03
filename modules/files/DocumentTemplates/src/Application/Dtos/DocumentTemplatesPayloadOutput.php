<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Dtos;

final readonly class DocumentTemplatesPayloadOutput implements \JsonSerializable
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
