<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Contracts\Authorization\GrantCondition;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;

/**
 * Enforces pipeline/board stage scoping (`stage_id ∈ allowed_stage_ids`) when `supportsStageScoping === true` (`S05 §2.1`).
 */
final readonly class StageScopeGrantCondition implements GrantCondition, FiltersAccessQueries
{
    public function allows(Grant|RoleContribution $grant, AccessRequest $request, EvaluationContext $context): bool
    {
        $fields = $grant->fields();
        $allowedStageIds = $this->extractAllowedStages($fields);
        $supportsStageScoping = (bool) ($fields['supports_stage_scoping'] ?? ($allowedStageIds !== null));

        if (!$supportsStageScoping || $allowedStageIds === null) {
            return true;
        }

        if ($allowedStageIds === []) {
            return false;
        }

        $stageId = $this->extractResourceStageId($request->resource() ?? $context->resource());
        if ($stageId === null || $stageId === '') {
            return false;
        }

        return in_array($stageId, $allowedStageIds, true);
    }

    public function predicate(
        AccessRequest $request,
        string $resourceType,
        EvaluationContext $context,
        Grant|RoleContribution|null $contribution = null,
    ): AccessPredicate {
        if ($contribution === null) {
            return AccessPredicate::deny();
        }

        $fields = $contribution->fields();
        $allowedStageIds = $this->extractAllowedStages($fields);
        $supportsStageScoping = (bool) ($fields['supports_stage_scoping'] ?? ($allowedStageIds !== null));

        if (!$supportsStageScoping || $allowedStageIds === null) {
            return AccessPredicate::pass();
        }

        if ($allowedStageIds === []) {
            return AccessPredicate::deny();
        }

        return count($allowedStageIds) === 1
            ? AccessPredicate::all(
                AccessPredicate::notNull('stage_id'),
                AccessPredicate::eq('stage_id', $allowedStageIds[0]),
            )
            : AccessPredicate::all(
                AccessPredicate::notNull('stage_id'),
                AccessPredicate::in('stage_id', $allowedStageIds),
            );
    }

    /**
     * @param array<string, mixed> $fields
     * @return ?list<string>
     */
    private function extractAllowedStages(array $fields): ?array
    {
        $raw = $fields['allowed_stage_ids'] ?? null;
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw)) {
            return [];
        }

        $stages = [];
        foreach ($raw as $item) {
            if (is_string($item) && $item !== '') {
                $stages[] = $item;
            }
        }

        return array_values(array_unique($stages));
    }

    private function extractResourceStageId(?object $resource): ?string
    {
        if ($resource === null) {
            return null;
        }

        if (method_exists($resource, 'stageId')) {
            $value = $resource->stageId();

            return is_string($value) ? $value : null;
        }

        foreach (['stage_id', 'stageId', 'stage'] as $property) {
            if (isset($resource->{$property}) && is_string($resource->{$property})) {
                return $resource->{$property};
            }
        }

        if (method_exists($resource, 'getAttribute')) {
            foreach (['stage_id', 'stage'] as $attr) {
                $value = $resource->getAttribute($attr);
                if (is_string($value) && $value !== '') {
                    return $value;
                }
            }
        }

        return null;
    }
}
