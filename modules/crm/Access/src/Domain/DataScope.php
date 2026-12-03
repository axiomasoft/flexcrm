<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain;

enum DataScope: string
{
    case None = 'none';
    case Own = 'own';
    case AssignedObject = 'assigned_object';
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
            self::AssignedObject => 15,
            self::Coassignee => 20,
            self::Department => 30,
            self::DepartmentTree => 40,
            self::Company => 50,
            self::HoldingSubtree => 60,
            self::HoldingAll => 70,
        };
    }

    /**
     * Incomparable Poset coverage relation (`ADR-N18`, S05 §1.2):
     * HoldingAll > HoldingSubtree > Company > {DepartmentTree > Department, Coassignee, AssignedObject} > Own > None.
     *
     * CRITICAL: Department, Coassignee, and AssignedObject are pairwise incomparable.
     */
    public function covers(self $requested): bool
    {
        if ($this === $requested || $requested === self::None) {
            return true;
        }

        return match ($this) {
            self::HoldingAll => true,
            self::HoldingSubtree => in_array($requested, [
                self::Company,
                self::DepartmentTree,
                self::Department,
                self::Coassignee,
                self::AssignedObject,
                self::Own,
            ], true),
            self::Company => in_array($requested, [
                self::DepartmentTree,
                self::Department,
                self::Coassignee,
                self::AssignedObject,
                self::Own,
            ], true),
            self::DepartmentTree => in_array($requested, [self::Department, self::Own], true),
            self::Department, self::Coassignee, self::AssignedObject => $requested === self::Own,
            self::Own, self::None => false,
        };
    }
}
