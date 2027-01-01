<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Tests\Unit;

use FlexCrm\Modules\SmartProcesses\Domain\Projection\ProjectionField;
use FlexCrm\Modules\SmartProcesses\Domain\Schema\CustomFieldValidator;
use FlexCrm\Modules\SmartProcesses\Domain\Schema\FieldDefinition;
use FlexCrm\Modules\SmartProcesses\Domain\Schema\FieldType;
use Flex\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Presentation\Api\Requests\SmartProcessRequest;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

final class SmartProcessFieldValidationTest extends TestCase
{
    private const string UUID = '018f0000-0000-7000-8000-000000000001';

    #[DataProvider('fieldTypes')]
    public function testValidatesEachFieldType(FieldType $type, mixed $valid, mixed $invalid, array $options = []): void
    {
        $definition = new FieldDefinition('field_key', $type, true, [], $options, null, false, false, false);
        $validator = new CustomFieldValidator();
        self::assertSame(['field_key' => $valid], $validator->validate(['field_key' => $valid], ['field_key' => $definition], 'new'));

        $this->assertProblemCode('smart_process.invalid_custom_field', static function () use ($validator, $definition, $invalid): void {
            $validator->validateValue($definition, $invalid);
        });
    }

    public static function fieldTypes(): iterable
    {
        yield 'string' => [FieldType::String, 'hello', str_repeat('x', 256)];
        yield 'text' => [FieldType::Text, str_repeat('x', 300), true];
        yield 'integer' => [FieldType::Integer, PHP_INT_MAX, '42'];
        yield 'decimal' => [FieldType::Decimal, '99999999999999999999.0001', '1.00001'];
        yield 'money' => [FieldType::Money, ['amount_minor' => PHP_INT_MAX, 'currency' => 'RUB'], ['amount_minor' => 1.5, 'currency' => 'RUB']];
        yield 'boolean' => [FieldType::Boolean, false, 0];
        yield 'date' => [FieldType::Date, '2024-02-29', '2025-02-29'];
        yield 'timestamp' => [FieldType::Timestamp, '2024-02-29T23:59:59.012345+03:00', '2024-02-29T12:00:00'];
        yield 'enum' => [FieldType::Enum, 'yes', 'other', ['yes', 'no']];
        yield 'multi-enum' => [FieldType::MultiEnum, ['yes', 'no'], ['yes', 'other'], ['yes', 'no']];
        yield 'user' => [FieldType::User, self::UUID, 'invalid'];
        yield 'department' => [FieldType::Department, [self::UUID], array_fill(0, 21, self::UUID)];
        yield 'entity' => [FieldType::Entity, ['id' => self::UUID, 'kind' => 'ticket'], ['id' => self::UUID]];
        yield 'file' => [FieldType::File, self::UUID, ['id' => self::UUID]];
    }

    public function testRejectsIllegalIndexDefinitions(): void
    {
        $this->assertProblemCode('smart_process.invalid_field_definition', static function (): void {
            new FieldDefinition('field_key', FieldType::Money, false, [], [], null, true, true, false);
        });
    }

    public function testRejectsUnknownCurrency(): void
    {
        $this->assertProblemCode('smart_process.invalid_custom_field', static function (): void {
            (new CustomFieldValidator())->validateValue(
                new FieldDefinition('field_key', FieldType::Money, false, [], [], null, true, false, false),
                ['amount_minor' => 12, 'currency' => 'ZZZ'],
            );
        });
    }

    public function testRequiresStageFieldsButAcceptsZero(): void
    {
        $validator = new CustomFieldValidator();
        $field = new FieldDefinition('field_key', FieldType::Integer, false, ['won'], [], 0, true, false, false);
        self::assertSame(['field_key' => 0], $validator->validate([], ['field_key' => $field], 'won', applyDefaults: true));
        $this->assertProblemCode('smart_process.required_custom_field', static function () use ($validator, $field): void {
            $validator->validate([], ['field_key' => $field], 'won');
        });
    }

    public function testOnlyReadyIndexesEnterTheSavedViewAllowlist(): void
    {
        $fields = [];
        foreach (['none', 'ready', 'backfilling', 'dropping'] as $state) {
            $fields[$state] = (object) ['id' => self::UUID, 'field_type' => 'decimal', 'index_state' => $state];
        }
        self::assertSame(['data.ready' => ['id' => self::UUID, 'type' => 'num']], ProjectionField::readyMappings($fields));
    }

    public function testRawRequestRejectsFractionalMinorUnits(): void
    {
        $request = Request::create('/', 'POST', content: '{"title":"Money","data":{"paid":{"amount_minor":1.5,"currency":"RUB"}}}');
        $this->assertProblemCode('smart_process.validation_failed', static function () use ($request): void {
            SmartProcessRequest::record($request, true);
        });
    }

    private function assertProblemCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected DomainProblem with code {$expectedCode}.");
        } catch (DomainProblem $problem) {
            self::assertSame($expectedCode, $problem->errorCode);
        }
    }

    public function testProjectionFiltersNormalizeTextAndUtcDates(): void
    {
        $filter = ['op' => 'and', 'args' => [
            ['op' => 'in', 'field' => 'data.label', 'value' => [' LOADER ', 'Truck']],
            ['op' => 'eq', 'field' => 'data.day', 'value' => '2026-01-01'],
        ]];
        $normalized = ProjectionField::normalize($filter, [
            'label' => (object) ['field_type' => 'string'],
            'day' => (object) ['field_type' => 'date'],
        ]);
        self::assertSame(['loader', 'truck'], $normalized['args'][0]['value']);
        self::assertSame('2026-01-01T00:00:00Z', $normalized['args'][1]['value']);
    }

    public function testRawRequestPreservesFullIntegerPrecisionAndRejectsDuplicateKeys(): void
    {
        $request = Request::create('/', 'POST', content: '{"title":"Money","data":{"paid":{"amount_minor":9223372036854775807,"currency":"RUB"}}}');
        self::assertSame(PHP_INT_MAX, SmartProcessRequest::record($request, true)['data']['paid']['amount_minor']);
        $this->expectException(DomainProblem::class);
        SmartProcessRequest::body(Request::create('/', 'POST', content: '{"title":"A","title":"B"}'));
    }
}
