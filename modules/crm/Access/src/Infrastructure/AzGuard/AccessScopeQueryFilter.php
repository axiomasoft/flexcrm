<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use FlexCrm\Modules\Access\Domain\DataScope;

/**
 * Live `AzGuard\Contracts\Authorization\FiltersAccessQueries` translating `DataScope`,
 * `GrantCondition` (`allowed_stage_ids`), and `Restriction` signals into exact two-valued
 * `AccessPredicate` boolean trees with explicit SQL `NULL` handling (`S05 §2.1`, `S11`).
 */
final readonly class AccessScopeQueryFilter implements FiltersAccessQueries
{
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
        $condition = OrgScopeResourceMatcher::grantConditions($fields, $request->permission()->local(), assignedObject: true);
        if ($condition === null) {
            return AccessPredicate::deny();
        }
        $scope = DataScope::from($fields['data_scope']);

        $actorId = $request->subject()->id();
        $companyId = $this->resolveCompanyId($fields, $context);
        $visibleCompanyIds = $this->extractStringList($fields['visible_company_ids'] ?? null);
        $subtreeCompanyIds = $this->extractStringList($fields['subtree_company_ids'] ?? null);
        if (array_key_exists('visible_company_ids', $fields)) {
            $subtreeCompanyIds = array_values(array_intersect($subtreeCompanyIds, $visibleCompanyIds));
        }
        $departmentIds = $this->extractStringList($fields['department_ids'] ?? null);
        $resourceIds = $this->extractStringList($fields['assigned_resource_ids'] ?? null);
        if (($scope === DataScope::HoldingSubtree && $subtreeCompanyIds === [])
            || ($scope === DataScope::HoldingAll && $visibleCompanyIds === [])) {
            return AccessPredicate::deny();
        }
        $ownerColumn = is_string($fields['owner_column'] ?? null) && $fields['owner_column'] !== ''
            ? $fields['owner_column']
            : OrgScopeResourceMatcher::ownerField($condition);

        $companyGuard = $companyId !== null
            ? AccessPredicate::all(AccessPredicate::notNull('company_id'), AccessPredicate::eq('company_id', $companyId))
            : AccessPredicate::deny();

        $scopePredicate = match ($scope) {
            DataScope::HoldingAll => $this->inColumnPredicate('company_id', $visibleCompanyIds),
            DataScope::HoldingSubtree => $this->inColumnPredicate('company_id', $subtreeCompanyIds),
            DataScope::Company => $companyGuard,
            DataScope::DepartmentTree, DataScope::Department => AccessPredicate::all(
                $companyGuard,
                $this->inColumnPredicate('department_id', $departmentIds),
            ),
            DataScope::Coassignee => AccessPredicate::all(
                $companyGuard,
                AccessPredicate::any(
                    AccessPredicate::all(AccessPredicate::notNull($ownerColumn), AccessPredicate::eq($ownerColumn, $actorId)),
                    AccessPredicate::exists(
                        'coassignees',
                        AccessPredicate::all(AccessPredicate::notNull('user_id'), AccessPredicate::eq('user_id', $actorId)),
                    ),
                ),
            ),
            DataScope::AssignedObject => $this->assignedObjectPredicate($companyGuard, $fields, $resourceIds),
            DataScope::Own => AccessPredicate::all(
                $companyGuard,
                AccessPredicate::notNull($ownerColumn),
                AccessPredicate::eq($ownerColumn, $actorId),
            ),
            DataScope::None => AccessPredicate::deny(),
        };

        return AccessPredicate::all(
            PreResolvedOrgScopeCompiler::withConditions($scopePredicate, $companyGuard, $actorId, $condition),
            PreResolvedOrgScopeCompiler::stagePredicate($fields['stage_scope'] ?? [], $request->permission()->local()),
            $this->stagePredicate($fields),
        );
    }

    /**
     * @param list<string> $values
     */
    private function inColumnPredicate(string $column, array $values): AccessPredicate
    {
        if ($values === []) {
            return AccessPredicate::deny();
        }

        return count($values) === 1
            ? AccessPredicate::all(AccessPredicate::notNull($column), AccessPredicate::eq($column, $values[0]))
            : AccessPredicate::all(AccessPredicate::notNull($column), AccessPredicate::in($column, $values));
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string> $resourceIds
     */
    private function assignedObjectPredicate(AccessPredicate $companyGuard, array $fields, array $resourceIds): AccessPredicate
    {
        $ids = $resourceIds;
        if ($ids === [] && is_string($fields['resource_ref'] ?? null) && $fields['resource_ref'] !== '') {
            $parts = explode(':', $fields['resource_ref'], 2);
            $ids = [count($parts) === 2 ? $parts[1] : $fields['resource_ref']];
        }

        return AccessPredicate::all($companyGuard, $this->inColumnPredicate('id', $ids));
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function stagePredicate(array $fields): AccessPredicate
    {
        if (!array_key_exists('allowed_stage_ids', $fields) || $fields['allowed_stage_ids'] === null) {
            return AccessPredicate::pass();
        }

        $stages = $this->extractStringList($fields['allowed_stage_ids']);

        return $this->inColumnPredicate('stage_id', $stages);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function resolveCompanyId(array $fields, EvaluationContext $context): ?string
    {
        foreach (['scope_company_id', 'company_id'] as $key) {
            if (is_string($fields[$key] ?? null) && $fields[$key] !== '') {
                return $fields[$key];
            }
        }
        if ($context->scope()->context->type() === 'company') {
            return $context->scope()->context->id();
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function extractStringList(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (!is_string($item) || $item === '') {
                return [];
            }
            $out[] = $item;
        }

        return array_values(array_unique($out));
    }
}
