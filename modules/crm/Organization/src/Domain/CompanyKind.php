<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Domain;

enum CompanyKind: string
{
    case HoldingRoot = 'holding_root';
    case LegalEntity = 'legal_entity';
    case Branch = 'branch';
}
