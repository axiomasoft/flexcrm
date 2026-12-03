<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\ValueObjects;

use DateTimeImmutable;
use FlexCrm\Sdk\Entity\EntityRef;
use InvalidArgumentException;

/**
 * Generic domain-agnostic wakeup intent dispatched outside PG transactions (`S04`).
 */
final readonly class WakeupIntent
{
    private const string TYPE_PATTERN = '/\A[a-z][a-z0-9_]{1,31}(\.[a-z][a-z0-9_]{1,47}){1,3}\z/';

    /**
     * @param array<string, scalar|null|array<mixed>> $payload
     */
    public function __construct(
        public EntityRef $entity,
        public string $wakeupType,
        public string $dedupeKey,
        public DateTimeImmutable $dueAt,
        public array $payload = [],
        public ?string $correlationId = null,
    ) {
        if (preg_match(self::TYPE_PATTERN, $wakeupType) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid wakeupType "%s".', $wakeupType));
        }

        if ($dedupeKey === '' || strlen($dedupeKey) > 255 || preg_match('/[\x00-\x1f\x7f]/', $dedupeKey) === 1) {
            throw new InvalidArgumentException('Wakeup dedupeKey must be 1..255 printable bytes.');
        }
    }
}
