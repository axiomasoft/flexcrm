<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

final readonly class ReadSceneSourceInput
{
    public function __construct(
        public string $nodeId,
        public string $objectId,
        public ?string $revisionId = null,
    ) {
        if (!self::isUuid($nodeId) || !self::isUuid($objectId)) {
            throw new InvalidArgumentException('Invalid canvas nodeId or objectId.');
        }
        if ($revisionId !== null && !self::isUuid($revisionId)) {
            throw new InvalidArgumentException('Invalid canvas revisionId.');
        }
    }

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        $allowed = ['kind', 'nodeId', 'objectId', 'revisionId'];
        if (array_diff(array_keys($payload), $allowed) !== []) {
            throw new InvalidArgumentException('Unexpected fields in canvas source reference.');
        }
        if (($payload['kind'] ?? null) !== 'canvas') {
            throw new InvalidArgumentException('Canvas source reference kind must be canvas.');
        }
        $nodeId = $payload['nodeId'] ?? null;
        $objectId = $payload['objectId'] ?? null;
        $revisionId = $payload['revisionId'] ?? null;
        if (!is_string($nodeId) || !is_string($objectId) || ($revisionId !== null && !is_string($revisionId))) {
            throw new InvalidArgumentException('Invalid canvas source reference types.');
        }

        return new self(
            nodeId: strtolower($nodeId),
            objectId: strtolower($objectId),
            revisionId: $revisionId !== null ? strtolower($revisionId) : null,
        );
    }

    /** @return array{kind: string, nodeId: string, objectId: string, revisionId?: string} */
    public function toReference(): array
    {
        $ref = [
            'kind' => 'canvas',
            'nodeId' => $this->nodeId,
            'objectId' => $this->objectId,
        ];
        if ($this->revisionId !== null) {
            $ref['revisionId'] = $this->revisionId;
        }

        return $ref;
    }

    private static function isUuid(string $value): bool
    {
        return strlen($value) === 36 && strtolower($value) === $value && Uuid::isValid($value);
    }
}
