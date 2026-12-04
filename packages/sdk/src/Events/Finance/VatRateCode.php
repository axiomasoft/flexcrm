<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Events\Finance;

enum VatRateCode: string
{
    case Exempt149_2_26 = 'vat_exempt_149_2_26';
    case Vat22 = 'vat_22';
    case Vat10 = 'vat_10';
    case Vat0 = 'vat_0';
    case UsnNoVat = 'usn_no_vat';
    case UsnVat5 = 'usn_vat_5';
    case UsnVat7 = 'usn_vat_7';
}
