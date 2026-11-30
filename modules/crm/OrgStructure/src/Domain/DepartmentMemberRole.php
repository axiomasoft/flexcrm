<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Domain;

enum DepartmentMemberRole: string
{
    case Member = 'member';
    case Head = 'head';
    case Deputy = 'deputy';
}
