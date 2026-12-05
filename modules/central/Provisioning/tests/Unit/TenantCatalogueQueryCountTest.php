<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Tests\Unit;

use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\SchemaDigestCalculator;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class TenantCatalogueQueryCountTest extends TestCase
{
    public function testCloneCatalogueHashReadsEachSurfaceOnceAcrossCells(): void
    {
        $queries = [];
        $prepares = 0;
        $pdo = new class($queries, $prepares) extends PDO {
            /** @param list<string> $queries */
            public function __construct(private array &$queries, private int &$prepares) {}

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                $this->queries[] = $query;

                return new class($this->rowsFor($query)) extends PDOStatement {
                    /** @param list<array<string, mixed>> $rows */
                    public function __construct(private readonly array $rows) {}

                    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                    {
                        return $this->rows;
                    }
                };
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $this->prepares++;

                return new class extends PDOStatement {
                    public function __construct() {}
                };
            }

            /** @return list<array<string, mixed>> */
            private function rowsFor(string $query): array
            {
                if (str_contains($query, 'pg_extension')) {
                    return [['name' => 'pgcrypto', 'schema_name' => 'ext', 'version' => '1.3']];
                }
                if (str_contains($query, 'pg_attribute')) {
                    return [
                        ['schema_name' => 'crm', 'table_name' => 'deals', 'name' => 'id', 'ordinal' => 1, 'type_name' => 'uuid', 'nullable' => false, 'default_expression' => null, 'identity_kind' => '', 'generated_kind' => '', 'collation_name' => null],
                        ['schema_name' => 'org', 'table_name' => 'companies', 'name' => 'id', 'ordinal' => 1, 'type_name' => 'uuid', 'nullable' => false, 'default_expression' => null, 'identity_kind' => 'a', 'generated_kind' => '', 'collation_name' => null],
                        ['schema_name' => 'org', 'table_name' => 'companies', 'name' => 'name', 'ordinal' => 2, 'type_name' => 'text', 'nullable' => 't', 'default_expression' => null, 'identity_kind' => '', 'generated_kind' => '', 'collation_name' => 'org.custom_ci'],
                    ];
                }
                if (str_contains($query, 'pg_constraint')) {
                    return [
                        ['schema_name' => 'org', 'table_name' => 'companies', 'name' => 'companies_pkey', 'type' => 'p', 'definition' => 'PRIMARY KEY (id)', 'validated' => true, 'deferrable' => false, 'initially_deferred' => 'f'],
                    ];
                }
                if (str_contains($query, 'pg_index')) {
                    return [
                        ['schema_name' => 'crm', 'table_name' => 'deals', 'name' => 'deals_pkey', 'definition' => 'CREATE UNIQUE INDEX deals_pkey ON crm.deals USING btree (id)', 'valid' => 't', 'ready' => 1],
                    ];
                }

                return [
                    ['schema_name' => 'crm', 'table_name' => 'deals', 'persistence' => 'p', 'replica_identity' => 'd'],
                    ['schema_name' => 'org', 'table_name' => 'companies', 'persistence' => 'p', 'replica_identity' => 'd'],
                ];
            }
        };

        $calculator = new SchemaDigestCalculator();
        $expected = [
            'format_version' => 1,
            'extensions' => [['name' => 'pgcrypto', 'schema' => 'ext', 'version' => '1.3']],
            'schemas' => [
                [
                    'name' => 'crm',
                    'tables' => [[
                        'name' => 'deals',
                        'persistence' => 'p',
                        'replica_identity' => 'd',
                        'columns' => [[
                            'name' => 'id', 'ordinal' => '1', 'type' => 'uuid', 'nullable' => false,
                            'default' => null, 'identity' => '', 'generated' => '', 'collation' => null,
                        ]],
                        'constraints' => [],
                        'indexes' => [[
                            'name' => 'deals_pkey',
                            'definition' => 'CREATE UNIQUE INDEX deals_pkey ON crm.deals USING btree (id)',
                            'valid' => true,
                            'ready' => true,
                        ]],
                    ]],
                ],
                [
                    'name' => 'org',
                    'tables' => [[
                        'name' => 'companies',
                        'persistence' => 'p',
                        'replica_identity' => 'd',
                        'columns' => [
                            [
                                'name' => 'id', 'ordinal' => '1', 'type' => 'uuid', 'nullable' => false,
                                'default' => null, 'identity' => 'a', 'generated' => '', 'collation' => null,
                            ],
                            [
                                'name' => 'name', 'ordinal' => '2', 'type' => 'text', 'nullable' => true,
                                'default' => null, 'identity' => '', 'generated' => '', 'collation' => 'org.custom_ci',
                            ],
                        ],
                        'constraints' => [[
                            'name' => 'companies_pkey', 'type' => 'p', 'definition' => 'PRIMARY KEY (id)',
                            'validated' => true, 'deferrable' => false, 'initially_deferred' => false,
                        ]],
                        'indexes' => [],
                    ]],
                ],
            ],
        ];

        self::assertSame(
            hash('sha256', $calculator->encodeSortedJson($expected)),
            $calculator->calculateTenantPostgresCatalogHash($pdo),
        );
        self::assertCount(5, $queries);
        self::assertSame(0, $prepares);
        $joined = implode("\n", $queries);
        self::assertStringNotContainsString('n.nspname = ?', $joined);
        self::assertSame(3, substr_count($joined, 'WITH rel AS'));
        self::assertStringContainsString('pg_attribute', $joined);
        self::assertStringContainsString('pg_constraint', $joined);
        self::assertStringContainsString('pg_index', $joined);
    }
}
