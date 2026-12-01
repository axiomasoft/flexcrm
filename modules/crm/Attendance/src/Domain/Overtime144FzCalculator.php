<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain;

use InvalidArgumentException;

final class Overtime144FzCalculator
{
    public const STANDARD_ANNUAL_CAP = 7200;
    public const EXTENDED_ANNUAL_CAP = 14400;
    public const DAILY_CAP = 240;

    public function calculate(
        int $requested, int $yearToDate, bool $collectiveAgreement, ?string $hazardClass, int $alreadyToday = 0,
    ): array {
        if (min($requested, $yearToDate, $alreadyToday) < 0) {
            throw new InvalidArgumentException('Overtime minutes must be nonnegative.');
        }
        $cap = $collectiveAgreement && in_array($hazardClass, ['1', '2', '3.1', '3.2'], true)
            ? self::EXTENDED_ANNUAL_CAP : self::STANDARD_ANNUAL_CAP;
        $allowed = min($requested, max(0, self::DAILY_CAP - $alreadyToday), max(0, $cap - $yearToDate));
        $at150 = min($allowed, max(0, 120 - $alreadyToday), max(0, self::STANDARD_ANNUAL_CAP - $yearToDate));

        return [
            'annual_cap_minutes' => $cap,
            'overtime_150_minutes' => $at150,
            'overtime_200_minutes' => $allowed - $at150,
            'unallocated_minutes' => $requested - $allowed,
            'medical_exam_day_entitled' => $yearToDate + $allowed > self::STANDARD_ANNUAL_CAP,
        ];
    }
}
