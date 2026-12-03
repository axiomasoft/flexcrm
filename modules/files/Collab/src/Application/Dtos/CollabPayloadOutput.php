<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

final readonly class CollabPayloadOutput implements \JsonSerializable
{
    /**
     * @param array<array-key, mixed> $payload
     * @param array<string, string> $headers
     */
    public function __construct(
        public array $payload = [],
        public int $statusCode = 200,
        public array $headers = [],
    ) {}

    /** @return array<array-key, mixed> */
    public function jsonSerialize(): array
    {
        return $this->payload;
    }
}
