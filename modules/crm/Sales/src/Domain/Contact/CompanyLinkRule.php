<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Contact;

use InvalidArgumentException;

final class CompanyLinkRule
{
    /** @param array<string, mixed> $fields */
    public static function assertValid(array $fields): void
    {
        $startedAt = $fields['started_at'] ?? null;
        $endedAt = $fields['ended_at'] ?? null;
        if (is_string($startedAt) && is_string($endedAt) && $endedAt < $startedAt) {
            throw new InvalidArgumentException('Company link ended_at cannot precede started_at.');
        }
    }
}
