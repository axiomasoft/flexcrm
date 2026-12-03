<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Domain\DataScope;
use FlexCrm\Modules\Access\Domain\Guards\AntiEscalationPolicyGuard;
use PHPUnit\Framework\TestCase;

final class AntiEscalationPolicyGuardTest extends TestCase
{
    private AntiEscalationPolicyGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->guard = new AntiEscalationPolicyGuard();
    }

    public function test_positive_poset_data_scope_and_fls_coverage(): void
    {
        // Company covers DepartmentTree, Department, Coassignee, AssignedObject, Own, None
        foreach ([
            DataScope::Company,
            DataScope::DepartmentTree,
            DataScope::Department,
            DataScope::Coassignee,
            DataScope::AssignedObject,
            DataScope::Own,
            DataScope::None,
        ] as $target) {
            self::assertTrue(DataScope::Company->covers($target), 'Company must cover '.$target->value);
            self::assertTrue(DataScope::HoldingSubtree->covers($target), 'HoldingSubtree must cover '.$target->value);
            self::assertTrue(DataScope::HoldingAll->covers($target), 'HoldingAll must cover '.$target->value);
        }

        // DepartmentTree covers Department, Own, None
        self::assertTrue(DataScope::DepartmentTree->covers(DataScope::DepartmentTree));
        self::assertTrue(DataScope::DepartmentTree->covers(DataScope::Department));
        self::assertTrue(DataScope::DepartmentTree->covers(DataScope::Own));
        self::assertTrue(DataScope::DepartmentTree->covers(DataScope::None));

        // FieldPolicyMode linear ordering ReadWrite(3) >= ReadOnly(2) >= Masked(1) >= Hidden(0)
        self::assertTrue(FieldPolicyMode::ReadWrite->covers(FieldPolicyMode::ReadWrite));
        self::assertTrue(FieldPolicyMode::ReadWrite->covers(FieldPolicyMode::ReadOnly));
        self::assertTrue(FieldPolicyMode::ReadWrite->covers(FieldPolicyMode::Masked));
        self::assertTrue(FieldPolicyMode::ReadWrite->covers(FieldPolicyMode::Hidden));
        self::assertTrue(FieldPolicyMode::ReadOnly->covers(FieldPolicyMode::Masked));
        self::assertTrue(FieldPolicyMode::Masked->covers(FieldPolicyMode::Hidden));

        // Valid narrower role mutation succeeds
        $this->guard->assertCanMutateRole(
            actorActiveRoleId: '0194f3a0-0001-7000-8000-000000000001',
            targetRoleId: '0194f3a0-0001-7000-8000-000000000002',
            actorPermissions: [
                'sales.deal.view' => [
                    'data_scope' => DataScope::Company,
                    'fls_overrides' => [
                        'id' => FieldPolicyMode::ReadOnly,
                        'updated_at' => FieldPolicyMode::ReadOnly,
                        'margin' => FieldPolicyMode::ReadWrite,
                        'phone' => FieldPolicyMode::ReadOnly,
                    ],
                    'allowed_stage_ids' => ['stage-1', 'stage-2'],
                ],
            ],
            targetPermissions: [
                'sales.deal.view' => [
                    'data_scope' => DataScope::DepartmentTree,
                    'fls_overrides' => [
                        'id' => FieldPolicyMode::ReadOnly,
                        'updated_at' => FieldPolicyMode::ReadOnly,
                        'margin' => FieldPolicyMode::Masked,
                        'phone' => FieldPolicyMode::Masked,
                    ],
                    'allowed_stage_ids' => ['stage-1'],
                ],
            ],
        );

        $this->addToAssertionCount(1);
    }

    public function test_negative_poset_incomparability_denies_department_coassignee_assigned_object_cross_grants(): void
    {
        $incomparablePairs = [
            [DataScope::Department, DataScope::Coassignee],
            [DataScope::Department, DataScope::AssignedObject],
            [DataScope::Coassignee, DataScope::Department],
            [DataScope::Coassignee, DataScope::AssignedObject],
            [DataScope::AssignedObject, DataScope::Department],
            [DataScope::AssignedObject, DataScope::Coassignee],
            [DataScope::DepartmentTree, DataScope::Coassignee],
            [DataScope::DepartmentTree, DataScope::AssignedObject],
        ];

        foreach ($incomparablePairs as [$actorScope, $targetScope]) {
            self::assertFalse(
                $actorScope->covers($targetScope),
                sprintf('%s must NOT cover incomparable %s', $actorScope->value, $targetScope->value),
            );

            try {
                $this->guard->assertCanMutateRole(
                    actorActiveRoleId: '0194f3a0-0001-7000-8000-000000000001',
                    targetRoleId: '0194f3a0-0001-7000-8000-000000000002',
                    actorPermissions: [
                        'sales.deal.view' => ['data_scope' => $actorScope],
                    ],
                    targetPermissions: [
                        'sales.deal.view' => ['data_scope' => $targetScope],
                    ],
                );
                self::fail(sprintf('Expected privilege_escalation_denied for %s -> %s.', $actorScope->value, $targetScope->value));
            } catch (DomainProblem $problem) {
                self::assertSame(403, $problem->httpStatus());
                self::assertSame('access.privilege_escalation_denied', $problem->errorCode);
            }
        }
    }

    public function test_negative_self_role_mutation_is_denied_with_403(): void
    {
        $roleId = '0194f3a0-0001-7000-8000-000000000001';

        try {
            $this->guard->assertCanMutateRole(
                actorActiveRoleId: $roleId,
                targetRoleId: $roleId,
                actorPermissions: [
                    'sales.deal.view' => ['data_scope' => DataScope::Company],
                ],
                targetPermissions: [
                    'sales.deal.view' => ['data_scope' => DataScope::Own],
                ],
            );
            self::fail('Expected self_role_mutation_denied.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.self_role_mutation_denied', $problem->errorCode);
        }
    }

    public function test_negative_fls_escalation_and_mandatory_system_visible_fields(): void
    {
        // Masked actor trying to grant ReadOnly -> 403 access.privilege_escalation_denied
        self::assertFalse(FieldPolicyMode::Masked->covers(FieldPolicyMode::ReadOnly));

        try {
            $this->guard->assertCanMutateRole(
                actorActiveRoleId: '0194f3a0-0001-7000-8000-000000000001',
                targetRoleId: '0194f3a0-0001-7000-8000-000000000002',
                actorPermissions: [
                    'sales.deal.view' => [
                        'data_scope' => DataScope::Company,
                        'fls_overrides' => ['margin' => FieldPolicyMode::Masked],
                    ],
                ],
                targetPermissions: [
                    'sales.deal.view' => [
                        'data_scope' => DataScope::Own,
                        'fls_overrides' => ['margin' => FieldPolicyMode::ReadOnly],
                    ],
                ],
            );
            self::fail('Expected FLS privilege_escalation_denied.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.privilege_escalation_denied', $problem->errorCode);
        }

        // Attempting to set mandatory system-visible fields (`id`, `updated_at`) to Hidden/Masked -> 422
        foreach (['id' => FieldPolicyMode::Hidden, 'updated_at' => FieldPolicyMode::Masked] as $field => $mode) {
            try {
                $this->guard->assertCanMutateRole(
                    actorActiveRoleId: '0194f3a0-0001-7000-8000-000000000001',
                    targetRoleId: '0194f3a0-0001-7000-8000-000000000002',
                    actorPermissions: [
                        'sales.deal.view' => [
                            'data_scope' => DataScope::Company,
                            'fls_overrides' => [$field => FieldPolicyMode::ReadWrite],
                        ],
                    ],
                    targetPermissions: [
                        'sales.deal.view' => [
                            'data_scope' => DataScope::Company,
                            'fls_overrides' => [$field => $mode],
                        ],
                    ],
                );
                self::fail(sprintf('Expected 422 for mandatory visible field "%s" set to "%s".', $field, $mode->value));
            } catch (DomainProblem $problem) {
                self::assertSame(422, $problem->httpStatus());
                self::assertSame('access.mandatory_field_visibility_violation', $problem->errorCode);
            }
        }
    }

    public function test_negative_fls_escalation_by_omission_and_empty_role_ids_fail_closed(): void
    {
        // Omitting an actor-restricted field with unknown catalog default resolves target to ReadWrite -> 403
        try {
            $this->guard->assertCanMutateRole(
                actorActiveRoleId: '0194f3a0-0001-7000-8000-000000000001',
                targetRoleId: '0194f3a0-0001-7000-8000-000000000002',
                actorPermissions: [
                    'sales.deal.view' => [
                        'data_scope' => DataScope::Company,
                        'fls_overrides' => ['margin' => FieldPolicyMode::Masked],
                    ],
                ],
                targetPermissions: [
                    'sales.deal.view' => [
                        'data_scope' => DataScope::Own,
                        'fls_overrides' => [],
                    ],
                ],
            );
            self::fail('Expected privilege_escalation_denied when actor-restricted FLS override is omitted.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.privilege_escalation_denied', $problem->errorCode);
        }

        // Omitting an actor-restricted field when catalog default is ReadOnly -> 403
        try {
            $this->guard->assertCanMutateRole(
                actorActiveRoleId: '0194f3a0-0001-7000-8000-000000000001',
                targetRoleId: '0194f3a0-0001-7000-8000-000000000002',
                actorPermissions: [
                    'sales.deal.view' => [
                        'data_scope' => DataScope::Company,
                        'fls_overrides' => ['margin' => FieldPolicyMode::Hidden],
                    ],
                ],
                targetPermissions: [
                    'sales.deal.view' => [
                        'data_scope' => DataScope::Own,
                    ],
                ],
                fieldCatalogByPermission: [
                    'sales.deal.view' => [
                        'margin' => ['default_mode' => FieldPolicyMode::ReadOnly],
                    ],
                ],
            );
            self::fail('Expected privilege_escalation_denied when omitted field inherits ReadOnly over actor Hidden.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.privilege_escalation_denied', $problem->errorCode);
        }

        // Omitting a field present only in fieldCatalog where catalog default is ReadWrite while actor holds ReadOnly -> 403
        try {
            $this->guard->assertCanMutateRole(
                actorActiveRoleId: '0194f3a0-0001-7000-8000-000000000001',
                targetRoleId: '0194f3a0-0001-7000-8000-000000000002',
                actorPermissions: [
                    'sales.deal.view' => [
                        'data_scope' => DataScope::Company,
                        'fls_overrides' => ['secret_notes' => FieldPolicyMode::ReadOnly],
                    ],
                ],
                targetPermissions: [
                    'sales.deal.view' => [
                        'data_scope' => DataScope::Own,
                    ],
                ],
                fieldCatalogByPermission: [
                    'sales.deal.view' => [
                        'secret_notes' => ['default_mode' => FieldPolicyMode::ReadWrite],
                    ],
                ],
            );
            self::fail('Expected privilege_escalation_denied for omitted field in fieldCatalog.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.privilege_escalation_denied', $problem->errorCode);
        }

        // Empty actorActiveRoleId or targetRoleId must fail closed with 403 access.privilege_escalation_denied
        foreach ([['', '0194f3a0-0001-7000-8000-000000000002'], ['0194f3a0-0001-7000-8000-000000000001', '']] as [$actorRole, $targetRole]) {
            try {
                $this->guard->assertCanMutateRole(
                    actorActiveRoleId: $actorRole,
                    targetRoleId: $targetRole,
                    actorPermissions: ['sales.deal.view' => ['data_scope' => DataScope::Company]],
                    targetPermissions: ['sales.deal.view' => ['data_scope' => DataScope::Own]],
                );
                self::fail('Expected privilege_escalation_denied for empty role ID.');
            } catch (DomainProblem $problem) {
                self::assertSame(403, $problem->httpStatus());
                self::assertSame('access.privilege_escalation_denied', $problem->errorCode);
            }
        }
    }
}
