<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Tax;

enum TaxSnapshotKind: string
{
    case Standard = 'standard';
    case Correction = 'correction';
}
