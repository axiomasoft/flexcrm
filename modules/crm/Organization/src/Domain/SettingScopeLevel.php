<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Domain;

enum SettingScopeLevel: string
{
    case Account = 'account';
    case Company = 'company';
    case User = 'user';
}
