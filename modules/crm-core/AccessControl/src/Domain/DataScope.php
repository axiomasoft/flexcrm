<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Domain;

enum DataScope: string
{
    case None = 'none';
    case Own = 'own';
    case Coassignee = 'coassignee';
    case Department = 'department';
    case DepartmentTree = 'department_tree';
    case Company = 'company';
    case HoldingSubtree = 'holding_subtree';
    case HoldingAll = 'holding_all';

    public function rank(): int
    {
        return match ($this) {
            self::None => 0,
            self::Own => 10,
            self::Coassignee => 20,
            self::Department => 30,
            self::DepartmentTree => 40,
            self::Company => 50,
            self::HoldingSubtree => 60,
            self::HoldingAll => 70,
        };
    }
}
