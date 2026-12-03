<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Services\FormulaAstValidator;
use PHPUnit\Framework\TestCase;

final class FormulaAstValidatorTest extends TestCase
{
    public function test_valid_acyclic_formula_ast(): void
    {
        $validator = new FormulaAstValidator();

        $graph = [
            'f_01jformula001' => [
                'kind' => 'op',
                'op' => 'mul',
                'args' => [
                    ['kind' => 'field_ref', 'field_uid' => 'f_01jqty000001'],
                    ['kind' => 'field_ref', 'field_uid' => 'f_01jprice0001'],
                ],
            ],
            'f_01jformula002' => [
                'kind' => 'op',
                'op' => 'add',
                'args' => [
                    ['kind' => 'field_ref', 'field_uid' => 'f_01jformula001'],
                    ['kind' => 'literal', 'value' => 500],
                ],
            ],
        ];

        $fieldTypes = [
            'f_01jqty000001' => 'integer',
            'f_01jprice0001' => 'money',
            'f_01jformula001' => 'formula',
            'f_01jformula002' => 'formula',
        ];

        $order = $validator->validateGraph($graph, $fieldTypes);
        self::assertSame(['f_01jformula001', 'f_01jformula002'], $order);
    }

    public function test_rejects_cyclic_formula_dependency(): void
    {
        $validator = new FormulaAstValidator();

        $cyclicGraph = [
            'f_01jfieldaaaa1' => [
                'kind' => 'op',
                'op' => 'add',
                'args' => [
                    ['kind' => 'field_ref', 'field_uid' => 'f_01jfieldbbbb2'],
                    ['kind' => 'literal', 'value' => 1],
                ],
            ],
            'f_01jfieldbbbb2' => [
                'kind' => 'op',
                'op' => 'mul',
                'args' => [
                    ['kind' => 'field_ref', 'field_uid' => 'f_01jfieldaaaa1'],
                    ['kind' => 'literal', 'value' => 2],
                ],
            ],
        ];

        try {
            $order = $validator->validateGraph($cyclicGraph);
            self::fail('Cyclic formula dependency must be rejected: '.implode(',', $order));
        } catch (DomainProblem $problem) {
            self::assertSame('smart_process.cyclic_formula_dependency', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }

        // Also reject forbidden eval operator and float literals
        try {
            $refs = $validator->validateAst([
                'kind' => 'op',
                'op' => 'eval',
                'args' => [['kind' => 'literal', 'value' => '1+1']],
            ]);
            self::fail('eval operator must be rejected: '.implode(',', $refs));
        } catch (DomainProblem $problem) {
            self::assertSame('smart_process.forbidden_formula_operator', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }

        try {
            $refs = $validator->validateAst([
                'kind' => 'literal',
                'value' => 3.14,
            ]);
            self::fail('float literal must be rejected: '.implode(',', $refs));
        } catch (DomainProblem $problem) {
            self::assertSame('smart_process.formula_float_forbidden', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }
    }
}
