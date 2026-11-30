<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Wakeup;

use DateTimeImmutable;
use InvalidArgumentException;
use stdClass;

final readonly class WakeupSchedule
{
    public function __construct(
        public WakeupTypeRegistry $type,
        public string $dedupeKey,
        public string $entityType,
        public string $entityId,
        public DateTimeImmutable $dueAt,
        public stdClass $payload,
    ) {
        self::assertKey($dedupeKey);
        if (!preg_match('/\A[a-z][a-z0-9_.-]{0,127}\z/', $entityType)
            || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $entityId)) {
            throw new InvalidArgumentException('Invalid wakeup entity.');
        }
    }

    public static function assertKey(string $key): void
    {
        if ($key === '' || strlen($key) > 255 || preg_match('/[\x00-\x1f\x7f]/', $key)) {
            throw new InvalidArgumentException('Invalid wakeup dedupe key.');
        }
    }
}
