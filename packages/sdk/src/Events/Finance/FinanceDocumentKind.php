<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Events\Finance;

enum FinanceDocumentKind: string
{
    case Ks2Act = 'ks'.'2_act';
    case Ks3Certificate = 'ks'.'3_certificate';
    case HospitalityFolio = 'hospitality_folio';
    case CommercialInvoice = 'commercial_invoice';
    case Upd503 = 'upd_503';
    case Ukd502Correction = 'ukd_502_correction';
    case CreditMemo = 'credit_memo';
}
