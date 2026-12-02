<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Tests\Unit;

use FlexCrm\Sdk\Settings\CascadeEvaluator;
use FlexCrm\Sdk\Settings\SettingDefinition;
use FlexCrm\Sdk\Settings\SettingOverrideLayer;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CascadeEvaluatorTest extends TestCase
{
    public function test_scope_levels_are_ordered_from_system_to_user(): void
    {
        self::assertSame(
            [1, 2, 3, 4, 5, 6, 7],
            array_map(static fn (SettingsScopeLevel $level): int => $level->value, SettingsScopeLevel::cases()),
        );
        self::assertTrue(SettingsScopeLevel::SYSTEM->isHigherThan(SettingsScopeLevel::USER));
        self::assertTrue(SettingsScopeLevel::ACCOUNT->isHigherThan(SettingsScopeLevel::COMPANY));
        self::assertFalse(SettingsScopeLevel::USER->isHigherThan(SettingsScopeLevel::ACTIVE_ROLE));
        self::assertFalse(SettingsScopeLevel::COMPANY->isHigherThan(SettingsScopeLevel::COMPANY));
    }

    public function test_empty_layers_return_default_value(): void
    {
        $result = (new CascadeEvaluator())->evaluate(self::definition(), []);

        self::assertSame('default', $result['value']);
        self::assertSame(SettingsScopeLevel::SYSTEM, $result['effective_level']);
        self::assertSame('system', $result['effective_scope_ref']);
        self::assertFalse($result['locked']);
        self::assertNull($result['locked_by_level']);
    }

    public function test_full_seven_level_cascade_with_unordered_layers(): void
    {
        $layers = [
            new SettingOverrideLayer(SettingsScopeLevel::DEPARTMENT, 'dept:5', 'department'),
            new SettingOverrideLayer(SettingsScopeLevel::USER, 'user:7', 'user'),
            new SettingOverrideLayer(SettingsScopeLevel::SYSTEM, 'system', 'system'),
            new SettingOverrideLayer(SettingsScopeLevel::ACTIVE_ROLE, 'role:6', 'active_role'),
            new SettingOverrideLayer(SettingsScopeLevel::ACCOUNT, 'account:3', 'account'),
            new SettingOverrideLayer(SettingsScopeLevel::PLAN_APP, 'app:construction', 'plan_app'),
            new SettingOverrideLayer(SettingsScopeLevel::COMPANY, 'company:4', 'company'),
        ];

        $evaluator = new CascadeEvaluator();
        $result = $evaluator->evaluate(self::definition(), $layers);

        self::assertSame('user', $result['value']);
        self::assertSame(SettingsScopeLevel::USER, $result['effective_level']);
        self::assertSame('user:7', $result['effective_scope_ref']);
        self::assertFalse($result['locked']);
        self::assertNull($result['locked_by_level']);

        $withoutUser = array_values(array_filter(
            $layers,
            static fn (SettingOverrideLayer $layer): bool => $layer->level !== SettingsScopeLevel::USER,
        ));
        $roleResult = $evaluator->evaluate(self::definition(), $withoutUser);
        self::assertSame('active_role', $roleResult['value']);
        self::assertSame(SettingsScopeLevel::ACTIVE_ROLE, $roleResult['effective_level']);
        self::assertSame('role:6', $roleResult['effective_scope_ref']);
    }

    public function test_sparse_layers_fall_through_to_most_specific_present_level(): void
    {
        $result = (new CascadeEvaluator())->evaluate(self::definition(), [
            new SettingOverrideLayer(SettingsScopeLevel::COMPANY, 'company:4', ['quiet' => true]),
            new SettingOverrideLayer(SettingsScopeLevel::PLAN_APP, 'plan:base', ['quiet' => false]),
        ]);

        self::assertSame(['quiet' => true], $result['value']);
        self::assertSame(SettingsScopeLevel::COMPANY, $result['effective_level']);
    }

    public function test_account_lock_blocks_all_more_specific_overrides(): void
    {
        $result = (new CascadeEvaluator())->evaluate(self::definition(), [
            new SettingOverrideLayer(SettingsScopeLevel::USER, 'user:7', 'user'),
            new SettingOverrideLayer(SettingsScopeLevel::COMPANY, 'company:4', 'company'),
            new SettingOverrideLayer(SettingsScopeLevel::ACCOUNT, 'account:3', 'account', lockedByParent: true),
            new SettingOverrideLayer(SettingsScopeLevel::ACTIVE_ROLE, 'role:6', 'active_role'),
            new SettingOverrideLayer(SettingsScopeLevel::DEPARTMENT, 'dept:5', 'department'),
            new SettingOverrideLayer(SettingsScopeLevel::PLAN_APP, 'plan:base', 'plan_app'),
        ]);

        self::assertSame('account', $result['value']);
        self::assertSame(SettingsScopeLevel::ACCOUNT, $result['effective_level']);
        self::assertSame('account:3', $result['effective_scope_ref']);
        self::assertTrue($result['locked']);
        self::assertSame(SettingsScopeLevel::ACCOUNT, $result['locked_by_level']);
    }

    public function test_company_lock_keeps_account_but_blocks_department_and_user(): void
    {
        $evaluator = new CascadeEvaluator();

        $result = $evaluator->evaluate(self::definition(), [
            new SettingOverrideLayer(SettingsScopeLevel::USER, 'user:7', 'user'),
            new SettingOverrideLayer(SettingsScopeLevel::DEPARTMENT, 'dept:5', 'department'),
            new SettingOverrideLayer(SettingsScopeLevel::COMPANY, 'company:4', 'company', lockedByParent: true),
            new SettingOverrideLayer(SettingsScopeLevel::ACCOUNT, 'account:3', 'account'),
        ]);

        self::assertSame('company', $result['value']);
        self::assertSame(SettingsScopeLevel::COMPANY, $result['effective_level']);
        self::assertTrue($result['locked']);
        self::assertSame(SettingsScopeLevel::COMPANY, $result['locked_by_level']);

        $accountOnly = $evaluator->evaluate(self::definition(), [
            new SettingOverrideLayer(SettingsScopeLevel::ACCOUNT, 'account:3', 'account'),
            new SettingOverrideLayer(SettingsScopeLevel::DEPARTMENT, 'dept:5', 'department', lockedByParent: true),
        ]);
        self::assertSame('department', $accountOnly['value']);
        self::assertSame(SettingsScopeLevel::DEPARTMENT, $accountOnly['locked_by_level']);
    }

    public function test_duplicate_level_layers_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $_ = (new CascadeEvaluator())->evaluate(self::definition(), [
            new SettingOverrideLayer(SettingsScopeLevel::COMPANY, 'company:4', 'a'),
            new SettingOverrideLayer(SettingsScopeLevel::COMPANY, 'company:9', 'b'),
        ]);
    }

    public function test_layers_below_max_override_level_are_ignored(): void
    {
        $definition = self::definition(SettingsScopeLevel::COMPANY);

        $result = (new CascadeEvaluator())->evaluate($definition, [
            new SettingOverrideLayer(SettingsScopeLevel::ACCOUNT, 'account:3', 'account'),
            new SettingOverrideLayer(SettingsScopeLevel::USER, 'user:7', 'user', lockedByParent: true),
            new SettingOverrideLayer(SettingsScopeLevel::DEPARTMENT, 'dept:5', 'department'),
        ]);

        self::assertSame('account', $result['value']);
        self::assertSame(SettingsScopeLevel::ACCOUNT, $result['effective_level']);
        self::assertFalse($result['locked']);
        self::assertNull($result['locked_by_level']);

        $userOnly = (new CascadeEvaluator())->evaluate($definition, [
            new SettingOverrideLayer(SettingsScopeLevel::USER, 'user:7', 'user'),
        ]);
        self::assertSame('default', $userOnly['value']);
        self::assertSame(SettingsScopeLevel::SYSTEM, $userOnly['effective_level']);
    }

    public function test_non_list_or_foreign_layers_are_rejected(): void
    {
        $evaluator = new CascadeEvaluator();

        try {
            $_ = $evaluator->evaluate(self::definition(), [1 => new SettingOverrideLayer(SettingsScopeLevel::USER, 'user:7', 'user')]); // @phpstan-ignore argument.type
            self::fail('Non-list layers must be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        $_ = $evaluator->evaluate(self::definition(), ['user']); // @phpstan-ignore argument.type
    }

    public function test_override_layer_requires_scope_ref(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $_ = new SettingOverrideLayer(SettingsScopeLevel::USER, '', 'user');
    }

    private static function definition(SettingsScopeLevel $maxOverrideLevel = SettingsScopeLevel::USER): SettingDefinition
    {
        return new SettingDefinition(
            key: 'sales.pipeline.lead_mode',
            jsonSchema202012: ['type' => ['string', 'object']],
            defaultValue: 'default',
            minEditableLevel: SettingsScopeLevel::ACCOUNT,
            maxOverrideLevel: $maxOverrideLevel,
        );
    }
}
