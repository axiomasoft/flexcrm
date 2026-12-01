<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\LegalHold;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class LegalHoldPlacement
{
    public function __construct(
        public string $drive,
        public string $targetType,
        public string $target,
        public string $basis,
        public ?DateTimeImmutable $until,
        public ?int $year = null,
        public ?int $retentionYears = null,
        public ?string $caseReference = null,
    ) {
        if (!in_array($targetType, ['drive', 'node', 'file_revision'], true)
            || !in_array($basis, ['fz402_art29', 'nk_art23', 'hr_archive', 'litigation', 'audit'], true)
            || ($targetType === 'drive' && $target !== $drive)) {
            throw new InvalidArgumentException('Invalid legal hold basis or target.');
        }
    }
}
