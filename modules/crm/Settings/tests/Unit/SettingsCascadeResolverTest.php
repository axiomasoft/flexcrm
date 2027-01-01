<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Tests\Unit;

use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Settings\Domain\Entities\SettingOverride;
use FlexCrm\Modules\Settings\Domain\Services\SettingsCascadeResolver;
use FlexCrm\Sdk\Settings\SettingDefinition;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use PHPUnit\Framework\TestCase;

final class SettingsCascadeResolverTest extends TestCase
{
    public function test_masks_every_secret_reference_and_respects_the_override_ceiling(): void
    {
        $resolver = new SettingsCascadeResolver();
        $definition = new SettingDefinition(
            'access.signing_key', ['type' => ['string', 'null']], 'private-default',
            maxOverrideLevel: SettingsScopeLevel::ACCOUNT, secret: true, clientVisible: false,
        );
        $account = new SettingOverride(UuidV7::generate(), null, $definition->key, SettingsScopeLevel::ACCOUNT, 'account', null, null);
        $user = new SettingOverride(UuidV7::generate(), null, $definition->key, SettingsScopeLevel::USER, 'user', null, 'unused', true);
        $result = $resolver->resolve($definition, [$user, $account]);

        self::assertSame(SettingsScopeLevel::ACCOUNT, $result->effectiveLevel);
        self::assertFalse($result->locked);
        self::assertSame(SettingsCascadeResolver::REDACTED_SECRET, $result->value);
        self::assertNull($result->winningOverride);
        foreach ($result->steps as $step) {
            self::assertContains($step->rawOrMaskedValue, [null, SettingsCascadeResolver::REDACTED_SECRET]);
        }

        $trusted = $resolver->resolve($definition, [$user, $account], maskSecrets: false);
        self::assertNull($trusted->value);
        self::assertSame($account, $trusted->winningOverride);
    }

    public function test_7level_cascade_and_ltree_department_inheritance(): void
    {
        $resolver = new SettingsCascadeResolver();
        $definition = new SettingDefinition(
            key: 'sales.pipeline.default_view',
            jsonSchema202012: [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'type' => 'string',
            ],
            defaultValue: 'default_list',
            minEditableLevel: SettingsScopeLevel::GLOBAL,
            maxOverrideLevel: SettingsScopeLevel::USER,
        );

        $accountId = '0194f3a0-0001-7000-8000-000000000001';
        $companyId = '0194f3a0-0002-7000-8000-000000000002';
        $deptRootId = '0194f3a0-0003-7000-8000-000000000003';
        $deptBranchId = '0194f3a0-0004-7000-8000-000000000004';
        $deptLeafId = '0194f3a0-0005-7000-8000-000000000005';
        $deptSiblingId = '0194f3a0-0006-7000-8000-000000000006';
        $roleId = '0194f3a0-0007-7000-8000-000000000007';
        $userId = '0194f3a0-0008-7000-8000-000000000008';

        $systemOverride = new SettingOverride(UuidV7::generate(), null, $definition->key, SettingsScopeLevel::GLOBAL, null, null, 'from_system', false, 1, 'global');
        $planOverride = new SettingOverride(UuidV7::generate(), null, $definition->key, SettingsScopeLevel::PLAN_APP, null, null, 'from_plan_app', false, 1, 'plan:base', $accountId);
        $accountOverride = new SettingOverride(UuidV7::generate(), null, $definition->key, SettingsScopeLevel::ACCOUNT, $accountId, null, 'from_account', false, 1, $accountId, $accountId);
        $companyOverride = new SettingOverride(UuidV7::generate(), $companyId, $definition->key, SettingsScopeLevel::COMPANY, $companyId, null, 'from_company', false, 1, $companyId, $accountId);
        $deptRootOverride = new SettingOverride(UuidV7::generate(), $companyId, $definition->key, SettingsScopeLevel::DEPARTMENT, $deptRootId, 'hq', 'from_dept_root', false, 1, $deptRootId, $accountId);
        $deptBranchOverride = new SettingOverride(UuidV7::generate(), $companyId, $definition->key, SettingsScopeLevel::DEPARTMENT, $deptBranchId, 'hq.sales', 'from_dept_sales', false, 1, $deptBranchId, $accountId);
        $deptLeafOverride = new SettingOverride(UuidV7::generate(), $companyId, $definition->key, SettingsScopeLevel::DEPARTMENT, $deptLeafId, 'hq.sales.enterprise', 'from_dept_enterprise', false, 1, $deptLeafId, $accountId);
        $deptSiblingOverride = new SettingOverride(UuidV7::generate(), $companyId, $definition->key, SettingsScopeLevel::DEPARTMENT, $deptSiblingId, 'hq.sales_emea', 'from_sibling_sales_emea', false, 1, $deptSiblingId, $accountId);
        $roleOverride = new SettingOverride(UuidV7::generate(), $companyId, $definition->key, SettingsScopeLevel::ACTIVE_ROLE, $roleId, null, 'from_active_role', false, 1, $roleId, $accountId);
        $userOverride = new SettingOverride(UuidV7::generate(), $companyId, $definition->key, SettingsScopeLevel::USER, $userId, null, 'from_user', false, 1, $userId, $accountId);

        // Full 7-level stack in shuffled order: User wins
        $allOverrides = [
            $userOverride,
            $deptLeafOverride,
            $companyOverride,
            $deptSiblingOverride,
            $systemOverride,
            $roleOverride,
            $deptRootOverride,
            $accountOverride,
            $planOverride,
            $deptBranchOverride,
        ];

        $fullResult = $resolver->resolve($definition, $allOverrides, 'hq.sales.enterprise');
        self::assertSame('from_user', $fullResult->value);
        self::assertSame(SettingsScopeLevel::USER, $fullResult->effectiveLevel);
        self::assertSame($userId, $fullResult->effectiveScopeRef);
        self::assertFalse($fullResult->locked);

        // Explain returns all 7 levels + expanded 3 matching ltree department nodes (9 steps total; sibling `hq.sales_emea` excluded!)
        $steps = $fullResult->steps;
        self::assertCount(9, $steps);
        self::assertSame('hq', $steps[4]->deptPath);
        self::assertSame('hq.sales', $steps[5]->deptPath);
        self::assertSame('hq.sales.enterprise', $steps[6]->deptPath);

        // Without User -> ActiveRole wins
        $withoutUser = [$systemOverride, $planOverride, $accountOverride, $companyOverride, $deptRootOverride, $deptBranchOverride, $deptLeafOverride, $deptSiblingOverride, $roleOverride];
        $roleResult = $resolver->resolve($definition, $withoutUser, 'hq.sales.enterprise');
        self::assertSame('from_active_role', $roleResult->value);
        self::assertSame(SettingsScopeLevel::ACTIVE_ROLE, $roleResult->effectiveLevel);

        // Without ActiveRole -> Leaf Department (`hq.sales.enterprise`) wins over parent departments (`hq`, `hq.sales`)
        $withoutRole = [$systemOverride, $planOverride, $accountOverride, $companyOverride, $deptRootOverride, $deptBranchOverride, $deptLeafOverride, $deptSiblingOverride];
        $leafDeptResult = $resolver->resolve($definition, $withoutRole, 'hq.sales.enterprise');
        self::assertSame('from_dept_enterprise', $leafDeptResult->value);
        self::assertSame(SettingsScopeLevel::DEPARTMENT, $leafDeptResult->effectiveLevel);

        // Inherited from parent department (`hq.sales`) when sub-department (`hq.sales.smb`) has no override of its own
        $inheritedDeptResult = $resolver->resolve($definition, $withoutRole, 'hq.sales.smb');
        self::assertSame('from_dept_sales', $inheritedDeptResult->value);
        self::assertSame(SettingsScopeLevel::DEPARTMENT, $inheritedDeptResult->effectiveLevel);
        self::assertSame($deptBranchId, $inheritedDeptResult->effectiveScopeRef);

        // Inherited from root department (`hq`) when `hq.hr` has no override of its own (and `hq.sales` is not a prefix of `hq.hr`)
        $rootDeptResult = $resolver->resolve($definition, $withoutRole, 'hq.hr');
        self::assertSame('from_dept_root', $rootDeptResult->value);
        self::assertSame($deptRootId, $rootDeptResult->effectiveScopeRef);

        // Without matching Department -> Company < Account < PlanApp < System < Default
        $companyResult = $resolver->resolve($definition, [$systemOverride, $planOverride, $accountOverride, $companyOverride], 'other_root.team');
        self::assertSame('from_company', $companyResult->value);

        $accountResult = $resolver->resolve($definition, [$systemOverride, $planOverride, $accountOverride]);
        self::assertSame('from_account', $accountResult->value);

        $planResult = $resolver->resolve($definition, [$systemOverride, $planOverride]);
        self::assertSame('from_plan_app', $planResult->value);

        $sysResult = $resolver->resolve($definition, [$systemOverride]);
        self::assertSame('from_system', $sysResult->value);

        $defaultResult = $resolver->resolve($definition, []);
        self::assertSame('default_list', $defaultResult->value);
        self::assertSame(SettingsScopeLevel::GLOBAL, $defaultResult->effectiveLevel);
        self::assertSame('global', $defaultResult->effectiveScopeRef);
        self::assertSame('global', $defaultResult->steps[0]->scopeRef);
    }

    public function test_locked_by_parent_blocks_child_override(): void
    {
        $resolver = new SettingsCascadeResolver();
        $definition = new SettingDefinition(
            key: 'org.security.mfa_required',
            jsonSchema202012: [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'type' => 'boolean',
            ],
            defaultValue: false,
            minEditableLevel: SettingsScopeLevel::ACCOUNT,
            maxOverrideLevel: SettingsScopeLevel::USER,
        );

        $accountId = '0194f3a0-0011-7000-8000-000000000011';
        $companyId = '0194f3a0-0012-7000-8000-000000000012';
        $deptParentId = '0194f3a0-0013-7000-8000-000000000013';
        $deptChildId = '0194f3a0-0014-7000-8000-000000000014';
        $roleId = '0194f3a0-0015-7000-8000-000000000015';
        $userId = '0194f3a0-0016-7000-8000-000000000016';

        // 1. Company lock freezes effective value and marks Department, ActiveRole, and User as ignoredDueToParentLock
        $lockedCompany = new SettingOverride(UuidV7::generate(), $companyId, $definition->key, SettingsScopeLevel::COMPANY, $companyId, null, true, true, 1, $companyId, $accountId);
        $childDept = new SettingOverride(UuidV7::generate(), $companyId, $definition->key, SettingsScopeLevel::DEPARTMENT, $deptChildId, 'hq.sales.team1', false, false, 1, $deptChildId, $accountId);
        $roleOverride = new SettingOverride(UuidV7::generate(), $companyId, $definition->key, SettingsScopeLevel::ACTIVE_ROLE, $roleId, null, false, false, 1, $roleId, $accountId);
        $userOverride = new SettingOverride(UuidV7::generate(), $companyId, $definition->key, SettingsScopeLevel::USER, $userId, null, false, false, 1, $userId, $accountId);

        $resolved = $resolver->resolve($definition, [$lockedCompany, $childDept, $roleOverride, $userOverride], 'hq.sales.team1');
        self::assertTrue($resolved->value);
        self::assertSame(SettingsScopeLevel::COMPANY, $resolved->effectiveLevel);
        self::assertTrue($resolved->locked);
        self::assertSame(SettingsScopeLevel::COMPANY, $resolved->lockedByLevel);

        $ignoredLevels = [];
        foreach ($resolved->steps as $step) {
            if ($step->ignoredDueToParentLock) {
                $ignoredLevels[] = $step->scopeLevel;
            }
        }
        self::assertSame(
            [SettingsScopeLevel::DEPARTMENT, SettingsScopeLevel::ACTIVE_ROLE, SettingsScopeLevel::USER],
            $ignoredLevels,
        );

        // Attempting to write an override at User, ActiveRole, or Department when Company is locked throws `settings.locked_by_parent`
        foreach ([
            [SettingsScopeLevel::DEPARTMENT, 'hq.sales.team1'],
            [SettingsScopeLevel::ACTIVE_ROLE, null],
            [SettingsScopeLevel::USER, null],
        ] as [$blockedScope, $deptPath]) {
            try {
                $resolver->assertOverrideAllowed($definition, $blockedScope, $deptPath, [$lockedCompany]);
                self::fail('Expected DomainProblem settings.locked_by_parent for scope '.$blockedScope->name);
            } catch (DomainProblem $problem) {
                self::assertSame('settings.locked_by_parent', $problem->errorCode);
                self::assertContains($problem->httpStatus(), [403, 409]);
            }
        }

        // Updating the Company level itself (or higher Account level) remains allowed so admins can unlock it
        $resolver->assertOverrideAllowed($definition, SettingsScopeLevel::COMPANY, null, [$lockedCompany]);
        $resolver->assertOverrideAllowed($definition, SettingsScopeLevel::ACCOUNT, null, [$lockedCompany]);

        // 2. Parent Department (`hq.sales`) lock blocks child Department (`hq.sales.team1`), ActiveRole, and User,
        //    while sibling Department (`hq.marketing`) and parent (`hq.sales`) itself are NOT blocked!
        $lockedParentDept = new SettingOverride(UuidV7::generate(), $companyId, $definition->key, SettingsScopeLevel::DEPARTMENT, $deptParentId, 'hq.sales', true, true, 1, $deptParentId, $accountId);

        try {
            $resolver->assertOverrideAllowed($definition, SettingsScopeLevel::DEPARTMENT, 'hq.sales.team1', [$lockedParentDept]);
            self::fail('Expected child department override to be blocked by parent department lock.');
        } catch (DomainProblem $problem) {
            self::assertSame('settings.locked_by_parent', $problem->errorCode);
        }

        try {
            $resolver->assertOverrideAllowed($definition, SettingsScopeLevel::USER, null, [$lockedParentDept]);
            self::fail('Expected user override in locked department subtree to be blocked.');
        } catch (DomainProblem $problem) {
            self::assertSame('settings.locked_by_parent', $problem->errorCode);
        }

        // Sibling department `hq.marketing` and parent department `hq.sales` itself are permitted
        $resolver->assertOverrideAllowed($definition, SettingsScopeLevel::DEPARTMENT, 'hq.marketing', [$lockedParentDept]);
        $resolver->assertOverrideAllowed($definition, SettingsScopeLevel::DEPARTMENT, 'hq.sales', [$lockedParentDept]);
    }
}
