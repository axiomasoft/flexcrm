<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Domain;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexChassis\Kernel\Hierarchy\LtreePathCodec;
use InvalidArgumentException;

/**
 * Pure hierarchy path planner using FlexChassis LtreePathCodec for cycle rejection
 * and deterministic subtree path rewriting.
 */
final class TreeMovePlanner
{
    /**
     * @param  list<array{id: string, path: string}>  $subtreeNodes
     * @return array{newRootPath: string, rewrites: array<string, string>}
     */
    public function planMove(
        string $movingNodeId,
        string $movingPath,
        ?string $newParentId,
        ?string $newParentPath,
        array $subtreeNodes,
    ): array {
        if ($newParentId !== null && $newParentId === $movingNodeId) {
            throw OrganizationProblems::hierarchyCycle('Cannot move a hierarchy node under itself.');
        }

        try {
            $validatedMoving = LtreePathCodec::validatePath($movingPath);
            if ($newParentId === null) {
                $newRootPath = LtreePathCodec::reparentPath($validatedMoving, null);
            } else {
                if ($newParentPath === null) {
                    throw OrganizationProblems::validationFailed('Target parent path is required when parent ID is set.');
                }
                $validatedTarget = LtreePathCodec::validatePath($newParentPath);
                if (LtreePathCodec::isAncestorOf($validatedMoving, $validatedTarget)) {
                    throw OrganizationProblems::hierarchyCycle(sprintf(
                        'Cannot move node "%s" under its descendant "%s".',
                        $validatedMoving,
                        $validatedTarget,
                    ));
                }
                $newRootPath = LtreePathCodec::reparentPath($validatedMoving, $validatedTarget);
            }

            $rewrites = [];
            foreach ($subtreeNodes as $node) {
                $rewrites[$node['id']] = LtreePathCodec::rewriteDescendantPath(
                    $node['path'],
                    $validatedMoving,
                    $newRootPath,
                );
            }
        } catch (InvalidArgumentException $e) {
            throw OrganizationProblems::validationFailed($e->getMessage(), previous: $e);
        }

        return [
            'newRootPath' => $newRootPath,
            'rewrites' => $rewrites,
        ];
    }

    public function childPath(?string $parentPath, string $childLabel): string
    {
        try {
            return $parentPath === null
                ? LtreePathCodec::validateLabel($childLabel)
                : LtreePathCodec::appendChild($parentPath, $childLabel);
        } catch (InvalidArgumentException $e) {
            throw OrganizationProblems::validationFailed($e->getMessage(), previous: $e);
        }
    }
}
