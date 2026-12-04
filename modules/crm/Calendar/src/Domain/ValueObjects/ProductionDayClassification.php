<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\ValueObjects;

/**
 * Classification of a production calendar date (`workday | weekend | holiday | pre_holiday_short`).
 */
final readonly class ProductionDayClassification
{
    public const string WORKDAY = 'workday';

    public const string WEEKEND = 'weekend';

    public const string HOLIDAY = 'holiday';

    public const string PRE_HOLIDAY_SHORT = 'pre_holiday_short';

    public const string WEEKEND_TRANSFER_WORKDAY = 'weekend_transfer_workday';

    public const string REGIONAL_HOLIDAY = 'regional_holiday';

    public function __construct(
        public string $dateYmd,
        public string $kind,
        public int $workMinutes,
        public bool $preHoliday = false,
    ) {}

    #[\NoDiscard]
    public function isWorkingDay(): bool
    {
        return $this->workMinutes > 0;
    }

    #[\NoDiscard]
    public function isHoliday(): bool
    {
        return $this->kind === self::HOLIDAY || $this->kind === self::REGIONAL_HOLIDAY;
    }

    #[\NoDiscard]
    public function isPreHoliday(): bool
    {
        return $this->preHoliday || $this->kind === self::PRE_HOLIDAY_SHORT;
    }
}
