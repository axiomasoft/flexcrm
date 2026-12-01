<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Domain\Tax;

final class Ffd12VatTagMapper
{
    public function tag(RuVatRate $rate, bool $calculated): int
    {
        return match ($rate) {
            RuVatRate::Exempt => 6,
            RuVatRate::Usn5 => $calculated ? 9 : 7,
            RuVatRate::Usn7 => $calculated ? 10 : 8,
            RuVatRate::Standard20 => $calculated ? 3 : 1,
            RuVatRate::Standard22 => $calculated ? 12 : 11,
        };
    }
}
