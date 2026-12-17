<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Access\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\Access\Application\Data\DepartmentImpactEvidence;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\PreResolvedOrgScopeCompiler;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgDepartmentScopePlanRepository;
use PHPUnit\Framework\TestCase;

final class DepartmentImpactPlanTest extends TestCase
{
    private const array PATHS = [
        'a' => 'org.a', 'b' => 'org.a.b', 'c' => 'org.aa', 'd' => 'org.d', 'e' => 'org.e',
    ];
    private const array MEMBERS = [
        ['department_id' => 'd', 'role' => 'deputy', 'is_primary' => false],
        ['department_id' => 'c', 'role' => 'member', 'is_primary' => true],
        ['department_id' => 'a', 'role' => 'head', 'is_primary' => false],
        ['department_id' => 'removed', 'role' => 'head', 'is_primary' => false],
    ];

    private static function grant(string $scope, array $condition = []): array
    {
        return ['effect' => 'allow', 'data_scope' => $scope, 'condition' => $condition, 'stage_scope' => [],
            'field_policy' => ['default_mode' => 'hidden', 'fields' => [
                'projectId' => ['mode' => 'read_only'],
                'assignee_id' => ['mode' => 'masked', 'mask_strategy' => 'inn_tail'],
            ]]];
    }

    public function test_default_and_explicit_membership_filters_match_the_live_compiler(): void
    {
        $permissions = [
            'tree' => self::grant('department_tree'),
            'department' => self::grant('department'),
            'primary' => self::grant('department', ['dept_membership_filter' => 'primary_only']),
            'expanded' => self::grant('department_tree', ['tree_from_all_memberships' => true]),
            'invalid' => self::grant('department', ['dept_membership_filter' => 'unknown']),
            'denied' => ['effect' => 'deny'] + self::grant('department_tree'),
        ];
        $regular = PreResolvedOrgScopeCompiler::forMemberships(['active_role_slug' => 'reader'], null,
            $permissions, self::MEMBERS, self::PATHS);
        self::assertSame(['a', 'd'], $regular['tree']['roots']);
        self::assertSame(['a', 'b', 'd'], $regular['tree']['ids']);
        self::assertSame(['a', 'c', 'd'], $regular['department']['ids']);
        self::assertSame(['c'], $regular['primary']['ids']);
        self::assertSame(['a', 'b', 'c', 'd'], $regular['expanded']['ids']);
        self::assertArrayNotHasKey('invalid', $regular);
        self::assertArrayNotHasKey('denied', $regular);
        $lead = PreResolvedOrgScopeCompiler::forMemberships(['active_role_slug' => 'department_head'], null,
            $permissions, self::MEMBERS, self::PATHS);
        self::assertSame(['a', 'd'], $lead['department']['ids']);
    }

    public function test_assignment_pin_is_independent_of_membership_and_never_falls_back_when_removed(): void
    {
        $pinned = PgDepartmentScopePlanRepository::planForMemberships([], self::PATHS, 'a', 'primary_only', true);
        self::assertSame(['a', 'b'], $pinned['ids']);
        self::assertNull($pinned['membership_filter']);
        $removed = PgDepartmentScopePlanRepository::planForMemberships(self::MEMBERS, self::PATHS, 'missing', 'any_membership', true);
        self::assertSame([], $removed['ids']);
        self::assertSame([], $removed['roots']);
    }

    public function test_large_tree_uses_the_ancestor_predicate_at_the_same_boundary_as_sql(): void
    {
        $paths = ['root' => 'r'];
        for ($i = 1; $i <= 503; ++$i) {
            $paths['leaf'.$i] = 'r.d'.$i;
        }
        $plan = PgDepartmentScopePlanRepository::planForMemberships([], $paths, 'root', 'lead_only', true);
        self::assertCount(PgDepartmentScopePlanRepository::ARRAY_LIMIT + 1, $plan['ids']);
        self::assertTrue(PreResolvedOrgScopeCompiler::matchesDepartment($plan, 'leaf503', ['root']));
        self::assertFalse(PreResolvedOrgScopeCompiler::matchesDepartment($plan, 'leaf1', ['different']));
    }

    public function test_acl_scope_and_fields_are_checked_for_each_role_separately(): void
    {
        $permission = 'projects.project.view';
        $build = static fn (string $role, string $pin): DepartmentImpactEvidence => new DepartmentImpactEvidence(
            new AccessEvaluationContext('account', '1', 'co', ScopeMode::Scoped, 'actor', $role, 'reader', 1, 1, 1, 1),
            new CompiledPermissionCatalog('test', '1', [], []), [$permission => self::grant('department')],
            $pin, self::MEMBERS, self::PATHS, ['group'], [],
        );
        $first = $build('first', 'a');
        $second = $build('second', 'c');
        $facts = ['company_id' => 'co', 'department_id' => 'a'];
        $entry = static fn (string $type, string $id): object => (object) [
            'subject_type' => $type, 'subject_id' => $id, 'active' => true, 'access_level' => 'read',
        ];
        $acl = [$entry('role', 'second')];
        self::assertFalse($first->allows($permission, $facts, $acl));
        self::assertFalse($second->allows($permission, $facts, $acl));
        self::assertTrue($first->allows($permission, $facts, [$entry('group', 'group')]));
        self::assertTrue($first->allows($permission, $facts, [$entry('department', 'c')]));
        self::assertFalse($first->allows($permission, ['company_id' => 'other'] + $facts, []));
        self::assertSame(['a' => 'org.a'], $first->projectPaths());
        $fields = $first->fields($permission, ['projectId', 'assignee_id', 'title']);
        self::assertSame(FieldPolicyMode::ReadOnly, $fields->mode('projectId'));
        self::assertFalse($fields->mode('assignee_id')->covers(FieldPolicyMode::ReadOnly));
        self::assertSame(FieldPolicyMode::Hidden, $fields->mode('title'));
        self::assertSame(FieldPolicyMode::Hidden, $first->fields('missing', ['projectId'])->mode('projectId'));
    }
}
