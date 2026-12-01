<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Domain\Tax;

enum RuVatRate: int
{
    case Exempt = 0;
    case Usn5 = 500;
    case Usn7 = 700;
    case Standard20 = 2000;
    case Standard22 = 2200;

    public function decimal(): string
    {
        return match ($this) {
            self::Exempt => '0',
            self::Usn5 => '0.05',
            self::Usn7 => '0.07',
            self::Standard20 => '0.20',
            self::Standard22 => '0.22',
        };
    }

    public function advanceDeductionAccount(): ?string
    {
        return match ($this) {
            self::Usn5, self::Usn7 => '76.АВ',
            default => null,
        };
    }
}
