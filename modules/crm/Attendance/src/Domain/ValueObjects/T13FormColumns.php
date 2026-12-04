<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\ValueObjects;

/**
 * Unified Russian Form № Т-13 row projection containing all 13 columns (графы 1..13)
 * with integer-minute durations and FLS masking metadata (`_fls_masked_fields`).
 */
final readonly class T13FormColumns
{
    /**
     * @param list<string> $col4FirstHalfCodes Day codes 1..15 (графа 4)
     * @param list<string> $col5SecondHalfCodes Day codes 16..end-of-month (графа 5)
     * @param list<string> $flsMaskedFields Masked fields when medical code FLS is denied
     */
    public function __construct(
        public int $col1RowNumber,
        public string $col2EmployeeNameAndPosition,
        public string $col3PersonnelNumber,
        public array $col4FirstHalfCodes,
        public array $col5SecondHalfCodes,
        public int $col6TotalDaysHalf1And2,
        public int $col7WorkedMinutesTotal,
        public string $col8PaymentTypeCode,
        public string $col9CostAccount,
        public string $col10AbsenceReasonCode,
        public int $col11AbsenceDaysCount,
        public int $col12AbsenceMinutesTotal,
        public int $col13NonAttendanceDaysCount,
        public array $flsMaskedFields = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toColumnsMap(): array
    {
        return [
            1 => $this->col1RowNumber,
            2 => $this->col2EmployeeNameAndPosition,
            3 => $this->col3PersonnelNumber,
            4 => $this->col4FirstHalfCodes,
            5 => $this->col5SecondHalfCodes,
            6 => $this->col6TotalDaysHalf1And2,
            7 => $this->col7WorkedMinutesTotal,
            8 => $this->col8PaymentTypeCode,
            9 => $this->col9CostAccount,
            10 => $this->col10AbsenceReasonCode,
            11 => $this->col11AbsenceDaysCount,
            12 => $this->col12AbsenceMinutesTotal,
            13 => $this->col13NonAttendanceDaysCount,
            '_fls_masked_fields' => $this->flsMaskedFields,
        ];
    }
}
