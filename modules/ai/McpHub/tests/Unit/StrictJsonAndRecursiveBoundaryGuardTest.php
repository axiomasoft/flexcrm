<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Tests\Unit;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Infrastructure\RecursiveBoundarySchemaValidator;
use FlexCrm\Modules\McpHub\Infrastructure\StrictJsonLexicalGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
foreach ([
    '/packages/kernel/src/Json/JsonObject.php',
    '/packages/kernel/src/Json/DuplicateJsonKeyException.php',
    '/packages/kernel/src/Json/StreamingJsonLexer.php',
    '/packages/kernel/src/Json/JcsCanonicalizer.php',
    '/packages/kernel/src/Problem/ProblemCategory.php',
    '/packages/kernel/src/Problem/FieldViolation.php',
    '/packages/kernel/src/Problem/DomainProblem.php',
    '/modules/ai/McpHub/src/Contracts/CanonicalJson.php',
    '/modules/ai/McpHub/src/Contracts/McpFailure.php',
    '/modules/ai/McpHub/src/Contracts/ToolRiskClass.php',
    '/modules/ai/McpHub/src/Contracts/ToolDescriptor.php',
    '/modules/ai/McpHub/src/Domain/Context/FlexMcpScopeContext.php',
    '/modules/ai/McpHub/src/Application/Services/ToolSchemaValidator.php',
    '/modules/ai/McpHub/src/Application/Services/CanonicalToolRegistry.php',
    '/modules/ai/McpHub/src/Application/Services/DynamicToolsetCatalog.php',
    '/modules/ai/McpHub/src/Infrastructure/StrictJsonLexicalGuard.php',
    '/modules/ai/McpHub/src/Infrastructure/RecursiveBoundarySchemaValidator.php',
] as $relPath) {
    if (is_file($repoRoot.$relPath)) {
        require_once $repoRoot.$relPath;
    }
}

final class StrictJsonAndRecursiveBoundaryGuardTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function duplicateJsonPayloadsProvider(): iterable
    {
        yield 'top-level duplicate' => ['{"a":1,"a":2}'];
        yield 'nested arguments duplicate' => ['{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"sales_get","arguments":{"deal_id":"1","deal_id":"2"}}}'];
        yield 'unicode-escaped duplicate key' => ['{"\u0061":1,"a":2}'];
        yield 'array item object duplicate' => ['{"items":[{"k":1,"k":2}]}'];
    }

    #[Test]
    #[DataProvider('duplicateJsonPayloadsProvider')]
    public function rejectsDuplicateJsonKeysBeforeJsonDecode(string $rawJson): void
    {
        try {
            StrictJsonLexicalGuard::assertNoDuplicateKeys($rawJson);
            self::fail('Expected duplicate JSON key to be rejected by StrictJsonLexicalGuard.');
        } catch (DomainProblem $problem) {
            self::assertSame(400, $problem->httpStatus());
            self::assertSame('mcp.duplicate_json_key', $problem->errorCode);
        }
    }

    #[Test]
    public function decodesValidStrictJsonObject(): void
    {
        $decoded = StrictJsonLexicalGuard::decodeStrictObject(
            '{"jsonrpc":"2.0","id":7,"method":"tools/list","params":{"cursor":"abc"}}',
        );

        self::assertSame('2.0', $decoded['jsonrpc']);
        self::assertSame(7, $decoded['id']);
        self::assertSame('tools/list', $decoded['method']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function forbiddenSchemasProvider(): iterable
    {
        yield 'root tenant_id' => [[
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => ['tenant_id' => ['type' => 'string']],
        ], 'mcp.boundary_schema_forbidden'];

        yield 'nested items camelCase companyId' => [[
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'filters' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => ['companyId' => ['type' => 'string']],
                    ],
                ],
            ],
        ], 'mcp.boundary_schema_forbidden'];

        yield 'oneOf activeRoleId' => [[
            'type' => 'object',
            'additionalProperties' => false,
            'oneOf' => [[
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => ['activeRoleId' => ['type' => 'string']],
            ]],
        ], 'mcp.boundary_schema_forbidden'];

        yield 'anyOf grants' => [[
            'type' => 'object',
            'additionalProperties' => false,
            'anyOf' => [[
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => ['grants' => ['type' => 'array', 'items' => ['type' => 'string']]],
            ]],
        ], 'mcp.boundary_schema_forbidden'];

        yield 'allOf host_scope_hash' => [[
            'type' => 'object',
            'additionalProperties' => false,
            'allOf' => [[
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => ['host_scope_hash' => ['type' => 'string']],
            ]],
        ], 'mcp.boundary_schema_forbidden'];

        yield '$defs mixed-case AcCoUnT_Id' => [[
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => ['sub' => ['$ref' => '#/$defs/Nested']],
            '$defs' => [
                'Nested' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => ['AcCoUnT_Id' => ['type' => 'string']],
                ],
            ],
        ], 'mcp.boundary_schema_forbidden'];

        yield 'float number type' => [[
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => ['amount' => ['type' => 'number']],
        ], 'mcp.float_schema_forbidden'];

        yield 'nullable number union type' => [[
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => ['rate' => ['type' => ['number', 'null']]],
        ], 'mcp.float_schema_forbidden'];

        yield 'open input object without additionalProperties false' => [[
            'type' => 'object',
            'properties' => ['title' => ['type' => 'string']],
        ], 'mcp.open_object_schema_forbidden'];
    }

    /**
     * @param array<string, mixed> $badSchema
     */
    #[Test]
    #[DataProvider('forbiddenSchemasProvider')]
    public function rejectsBoundaryFieldsAndFloatsAcrossJsonSchema202012Keywords(array $badSchema, string $expectedCode): void
    {
        $validator = new RecursiveBoundarySchemaValidator();

        try {
            $validator->validate($badSchema, isInput: true);
            self::fail('Expected RecursiveBoundarySchemaValidator to reject unsafe schema.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame($expectedCode, $problem->errorCode);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function forbiddenRuntimeArgumentsProvider(): iterable
    {
        yield 'nested company_id' => [
            ['filter' => ['nested' => ['company_id' => '01950000-0000-7000-8000-000000000002']]],
            'mcp.boundary_argument_forbidden',
        ];
        yield 'array item camelCase actorId' => [
            ['records' => [['actorId' => '01950000-0000-7000-8000-000000000003']]],
            'mcp.boundary_argument_forbidden',
        ];
        yield 'hostScopeHash injection' => [
            ['meta' => ['hostScopeHash' => str_repeat('a', 64)]],
            'mcp.boundary_argument_forbidden',
        ];
        yield 'float 12.34 at root' => [
            ['price' => 12.34],
            'mcp.float_argument_forbidden',
        ];
        yield 'nested float in list' => [
            ['lines' => [['qty' => 2, 'unit_amount' => 99.95]]],
            'mcp.float_argument_forbidden',
        ];
    }

    /**
     * @param array<string, mixed> $badArgs
     */
    #[Test]
    #[DataProvider('forbiddenRuntimeArgumentsProvider')]
    public function rejectsNestedBoundaryFieldsAndFloatsInRuntimeArguments(array $badArgs, string $expectedCode): void
    {
        try {
            DynamicToolsetCatalog::assertBoundaryFreeRecursive($badArgs);
            self::fail('Expected DynamicToolsetCatalog::assertBoundaryFreeRecursive to reject unsafe arguments.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame($expectedCode, $problem->errorCode);
        }
    }

    #[Test]
    public function validatesCanonicalV2SchemaArtifactAndAllBuiltInDescriptors(): void
    {
        $schemaPath = dirname(__DIR__, 5).'/contracts/_shared/mcp-tool-descriptor.v2.schema.json';
        self::assertFileExists($schemaPath);

        $raw = (string) file_get_contents($schemaPath);
        $v2Schema = StrictJsonLexicalGuard::decodeStrictObject($raw);

        self::assertSame('https://json-schema.org/draft/2020-12/schema', $v2Schema['$schema']);
        self::assertSame(2, $v2Schema['properties']['schema_version']['const']);
        self::assertSame('^(?!mcp__)[a-z][a-z0-9_]{2,63}$', $v2Schema['properties']['name']['pattern']);
        self::assertSame('^jcs-sha256-v1:[0-9a-f]{64}$', $v2Schema['properties']['contract_hash']['pattern']);
        self::assertArrayHasKey('ForbiddenBoundaryPropertyNames', $v2Schema['$defs']);
        self::assertArrayHasKey('BoundaryFreeObjectSchema', $v2Schema['$defs']);
        self::assertArrayHasKey('RecursiveBoundaryFreeNode', $v2Schema['$defs']);
        self::assertArrayHasKey('NoFloatSchemaNode', $v2Schema['$defs']);

        $jcs = new class(new JcsCanonicalizer()) implements CanonicalJson {
            public function __construct(private readonly JcsCanonicalizer $inner) {}

            public function canonicalize(string $json, bool $zeroFloat = false): string
            {
                return $this->inner->canonicalize($json, $zeroFloat);
            }
        };

        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), $jcs);
        $registry->registerCanonicalAiAndAifinaTools();

        $validator = new RecursiveBoundarySchemaValidator();
        $descriptors = $registry->v2Descriptors();
        self::assertCount(16, $descriptors);

        foreach ($descriptors as $name => $descriptor) {
            self::assertMatchesRegularExpression('/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/', $name);
            self::assertStringNotContainsString('.', $name);
            $validator->validateDescriptor($descriptor);
        }
    }

    #[Test]
    public function canonicalToolRegistryEnforcesRecursiveBoundaryAndNoFloatGuardsAtRegistration(): void
    {
        $jcs = new class(new JcsCanonicalizer()) implements CanonicalJson {
            public function __construct(private readonly JcsCanonicalizer $inner) {}

            public function canonicalize(string $json, bool $zeroFloat = false): string
            {
                return $this->inner->canonicalize($json, $zeroFloat);
            }
        };

        $baseDescriptor = static fn (array $inputSchema, ?array $outputSchema = null): array => [
            'schema_version' => 2,
            'name' => 'sales_test_tool',
            'x-flexcrm-logical-tool' => 'sales.test_tool',
            'operation_id' => 'sales.test.execute',
            'handler_fqcn' => 'FlexCrm\\Modules\\Sales\\Application\\Queries\\TestQuery',
            'module' => 'sales',
            'owner_cell' => 'crm',
            'description' => 'Validate recursive boundary and zero-float schema enforcement.',
            'pinned' => false,
            'deferred' => true,
            'cache_scope' => 'principal',
            'risk_mode' => 'read',
            'required_tariff_slot' => 'plan:base',
            'required_tariff_feature' => 'sales.core.enabled',
            'required_permissions' => ['sales.item.view'],
            'input_schema' => $inputSchema,
            ...($outputSchema !== null ? ['output_schema' => $outputSchema] : []),
        ];

        // 1. Nested $defs boundary key (`activeCompanyId` caught specifically by RecursiveBoundarySchemaValidator)
        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), $jcs);
        try {
            $registry->registerArrayDescriptor($baseDescriptor([
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => ['filter' => ['$ref' => '#/$defs/Filter']],
                '$defs' => [
                    'Filter' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => ['activeCompanyId' => ['type' => 'string']],
                    ],
                ],
            ]));
            self::fail('Expected nested $defs boundary key to be rejected during registration.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('mcp.boundary_schema_forbidden', $problem->errorCode);
        }

        // 2. Nested oneOf boundary key (`actorUserId` caught by RecursiveBoundarySchemaValidator)
        try {
            $registry->registerArrayDescriptor($baseDescriptor([
                'type' => 'object',
                'additionalProperties' => false,
                'oneOf' => [[
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => ['actorUserId' => ['type' => 'string']],
                ]],
            ]));
            self::fail('Expected nested oneOf boundary key to be rejected during registration.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('mcp.boundary_schema_forbidden', $problem->errorCode);
        }

        // 3. type: "number" in input_schema rejected at registration
        try {
            $registry->registerArrayDescriptor($baseDescriptor([
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => ['amount' => ['type' => 'number']],
            ]));
            self::fail('Expected type: number in input_schema to be rejected during registration.');
        } catch (DomainProblem|McpFailure) {
            self::assertTrue(true);
        }

        // 4. type: "number" in output_schema caught specifically by RecursiveBoundarySchemaValidator
        try {
            $registry->registerArrayDescriptor($baseDescriptor(
                [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => ['item_id' => ['type' => 'string']],
                ],
                [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => ['total' => ['type' => 'number']],
                ],
            ));
            self::fail('Expected type: number in output_schema to be rejected by RecursiveBoundarySchemaValidator.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('mcp.float_schema_forbidden', $problem->errorCode);
        }
    }
}
