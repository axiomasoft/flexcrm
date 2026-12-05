<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Tests\Unit;

use FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\PgCustomFieldDefinitionRepository;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

final class PgCustomFieldDefinitionListQueryTest extends TestCase
{
    private const string COMPANY = '0194f3a0-0102-7000-8000-000000000002';

    private const string BUDGET = '0194f3a0-0500-7000-8000-000000000001';

    private const string STATUS = '0194f3a0-0500-7000-8000-000000000002';

    public function testListByEntityTypeJoinsOptionsOnceUnderTheCompanyPredicate(): void
    {
        $sql = '';
        $bindings = [];
        $selects = 0;
        $db = $this->createMock(ConnectionInterface::class);
        $db->expects(self::once())->method('select')->willReturnCallback(
            function (string $query, array $params = [], bool $useReadPdo = true) use (&$sql, &$bindings, &$selects): array {
                self::assertFalse($useReadPdo);
                $sql = $query;
                $bindings = $params;
                ++$selects;

                return [
                    $this->definition(self::BUDGET, 'budget', 'enum_single', 'no', 0, '0194f3a0-0600-7000-8000-000000000001'),
                    $this->definition(self::BUDGET, 'budget', 'enum_single', 'yes', 1, '0194f3a0-0600-7000-8000-000000000002'),
                    $this->definition(self::STATUS, 'status', 'text', null, null, null),
                    'not-a-row',
                ];
            },
        );

        $rows = (new PgCustomFieldDefinitionRepository($db))->listByEntityType(self::COMPANY, 'sp.contracts');

        self::assertSame(1, $selects);
        self::assertSame([self::COMPANY, 'sp.contracts'], $bindings);
        self::assertStringContainsString('LEFT JOIN smart_process.custom_field_options o', $sql);
        self::assertStringContainsString('o.company_id = d.company_id AND o.field_definition_id = d.id', $sql);
        self::assertStringContainsString('d.company_id = ?::uuid AND d.entity_type_key = ?', $sql);
        self::assertSame(['budget', 'status'], array_column($rows, 'field_slug'));
        self::assertSame([
            ['option_key' => 'no', 'sort_order' => 0, 'company_id' => self::COMPANY, 'field_definition_id' => self::BUDGET],
            ['option_key' => 'yes', 'sort_order' => 1, 'company_id' => self::COMPANY, 'field_definition_id' => self::BUDGET],
        ], array_map(
            static fn (array $option): array => [
                'option_key' => $option['option_key'],
                'sort_order' => $option['sort_order'],
                'company_id' => $option['company_id'],
                'field_definition_id' => $option['field_definition_id'],
            ],
            $rows[0]['options'],
        ));
        self::assertSame([], $rows[1]['options']);
        self::assertTrue($rows[0]['is_indexed']);
        self::assertNull($rows[1]['decimal_scale']);
    }

    private function definition(
        string $id,
        string $slug,
        string $type,
        ?string $optionKey,
        ?int $sortOrder,
        ?string $optionId,
    ): object {
        return (object) [
            'id' => $id,
            'company_id' => self::COMPANY,
            'entity_type_key' => 'sp.contracts',
            'field_uid' => 'f_01j'.$slug,
            'field_slug' => $slug,
            'field_type' => $type,
            'decimal_scale' => null,
            'dictionary_id' => null,
            'formula_ast' => null,
            'is_indexed' => 't',
            'is_unique' => 'f',
            'is_required' => 'f',
            'config_json' => '{}',
            'option_id' => $optionId,
            'option_company_id' => $optionId === null ? null : self::COMPANY,
            'option_field_definition_id' => $optionId === null ? null : $id,
            'option_key' => $optionKey,
            'label' => $optionKey,
            'sort_order' => $sortOrder,
        ];
    }
}
