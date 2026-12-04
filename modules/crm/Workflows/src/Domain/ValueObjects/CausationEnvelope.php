<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * Causation & correlation envelope enforcing Barrier 1 (`MAX_CHAIN_DEPTH = 8`, clamped to `[0..9]`).
 */
final readonly class CausationEnvelope
{
    public const int MAX_CHAIN_DEPTH = 8;

    public const int CLAMP_MAX_DEPTH = 9;

    public const string ENTITY_REF_PATTERN = '/\A[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*:[0-9a-fA-F-]{36}\z/';

    public int $depth;

    public function __construct(
        public string $correlationId,
        public string $causationId,
        int $rawDepth,
    ) {
        if (trim($correlationId) === '' || trim($causationId) === '') {
            throw new InvalidArgumentException('CausationEnvelope requires non-empty correlationId and causationId.');
        }

        $this->depth = max(0, min(self::CLAMP_MAX_DEPTH, $rawDepth));
    }

    #[\NoDiscard]
    public function exceedsMaxDepth(): bool
    {
        return $this->depth > self::MAX_CHAIN_DEPTH;
    }

    #[\NoDiscard]
    public function nextHop(string $newCausationId): self
    {
        return new self(
            correlationId: $this->correlationId,
            causationId: $newCausationId,
            rawDepth: $this->depth + 1,
        );
    }

    #[\NoDiscard]
    public static function isValidEntityRef(string $entityRef): bool
    {
        return preg_match(self::ENTITY_REF_PATTERN, $entityRef) === 1;
    }

    #[\NoDiscard]
    public static function assertEntityRef(string $entityRef): string
    {
        if (! self::isValidEntityRef($entityRef)) {
            throw new InvalidArgumentException(sprintf(
                'EntityRef "%s" must match ^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*:[0-9a-fA-F-]{36}$.',
                $entityRef,
            ));
        }

        return $entityRef;
    }
}
