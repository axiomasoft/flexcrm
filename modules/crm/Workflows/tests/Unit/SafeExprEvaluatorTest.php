<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Unit;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Workflows\Domain\Expression\SafeExprEvaluator;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowFingerprint;
use FlexChassis\Kernel\Problem\DomainProblem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SafeExprEvaluatorTest extends TestCase
{
    public function testExactDecimalAndMoneyComparison(): void
    {
        $evaluator = new SafeExprEvaluator();
        $expression = ['op' => 'gt', 'args' => [
            ['var' => 'subject.balance'], ['type' => 'decimal', 'value' => '9007199254740993.0000000000000001'],
        ]];
        self::assertTrue($evaluator->evaluate($expression, ['subject' => ['balance' => '9007199254740993.0000000000000002']],
            ['subject.balance' => 'decimal']));
        $money = ['op' => 'gt', 'args' => [
            ['var' => 'subject.balance'], ['money' => ['amount_minor' => '9007199254740993', 'currency' => 'RUB']],
        ]];
        self::assertFalse($evaluator->evaluate($money, ['subject' => ['balance' => ['amount_minor' => '9007199254740994', 'currency' => 'EUR']]],
            ['subject.balance' => 'money']));
    }

    public function testMissingValuesAndShortCircuit(): void
    {
        $expression = ['op' => 'or', 'args' => [
            ['op' => 'is_null', 'args' => [['var' => 'subject.missing']]], ['var' => 'context.flag'],
        ]];
        self::assertTrue((new SafeExprEvaluator())->evaluate($expression, ['context' => ['flag' => 6.0]],
            ['subject.missing' => 'string', 'context.flag' => 'bool']));
    }

    #[DataProvider('invalidExpressions')]
    public function testRuntimeRejectsInvalidExpressions(array $syntax): void
    {
        try {
            (new SafeExprEvaluator())->evaluate($syntax, []);
            self::fail('Expected DomainProblem with legacy code WFL_GRAPH_INVALID_EXPR.');
        } catch (DomainProblem $problem) {
            self::assertSame('WFL_GRAPH_INVALID_EXPR', $problem->legacyV1Code());
        }
    }

    public static function invalidExpressions(): iterable
    {
        yield 'method calls' => [['op' => 'call', 'args' => [['var' => 'subject.__destruct']]]];
        yield 'other namespace' => [['op' => 'is_null', 'args' => [['var' => 'system.secret']]]];
        yield 'float' => [['op' => 'is_null', 'args' => [['value' => 1.25]]]];
        yield 'long UTF-8 literal' => [['op' => 'is_null', 'args' => [['value' => str_repeat('я', 129)]]]];
        yield 'fractional money' => [['op' => 'is_null', 'args' => [['money' => ['amount_minor' => '1.23', 'currency' => 'RUB']]]]];
        yield 'type mismatch' => [['op' => 'lt', 'args' => [['value' => 1], ['value' => '1']]]];
    }

    public function testWorkflowOperationIdsUseCanonicalObjectOrdering(): void
    {
        $fingerprint = new WorkflowFingerprint(new JcsCanonicalizer());
        self::assertSame('wf1:'.hash('sha256', '{"a":1,"b":2}'), $fingerprint->operation(['b' => 2, 'a' => 1]));
    }
}
