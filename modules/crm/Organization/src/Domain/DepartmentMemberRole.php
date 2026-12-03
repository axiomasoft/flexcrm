<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Domain;

enum DepartmentMemberRole: string
{
    case Member = 'member';
    case Head = 'head';
    case Deputy = 'deputy';
}
