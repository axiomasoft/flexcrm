<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Fiscal;

enum Ffd12ReceiptKind: string
{
    case Sale = 'sale';
    case Refund = 'refund';
    case CorrectionSale = 'correction_sale';
    case CorrectionRefund = 'correction_refund';
}
