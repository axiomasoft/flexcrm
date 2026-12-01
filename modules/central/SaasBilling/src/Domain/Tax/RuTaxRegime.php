<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Domain\Tax;

enum RuTaxRegime: string
{
    case Standard = 'standard_22';
    case UsnExempt = 'usn_exempt';
    case UsnVat5 = 'usn_vat_5';
    case UsnVat7 = 'usn_vat_7';

    public function exemptionReason(bool $softwareRegistryExempt): ?string
    {
        return match (true) {
            $softwareRegistryExempt => 'ru_nk_149_2_26',
            $this === self::UsnExempt => 'ru_usn_exempt',
            default => null,
        };
    }
}
