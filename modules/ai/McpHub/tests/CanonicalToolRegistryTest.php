<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Tests;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\WireCanonicalJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class CanonicalToolRegistryTest extends TestCase
{
    /** @param list<string> $path */
    #[DataProvider('forbiddenSchemaPaths')]
    public function testRejectsNestedBoundaryNames(array $path): void
    {
        $node = (object) ['type' => 'string'];
        foreach (array_reverse($path) as $key) {
            $node = $key === '0' ? [$node] : (object) [$key => $node];
        }
        $this->expectExceptionMessage('boundary_parameter_forbidden');
        $this->registry()->register(self::descriptor($node));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function forbiddenSchemaPaths(): iterable
    {
        yield 'company' => [['properties', 'CoMpAnY_iD']];
        yield 'camel case' => [['properties', 'companyId']];
        yield 'active role' => [['allOf', '0', 'properties', 'activeRoleId']];
        yield 'grants' => [['oneOf', '0', 'properties', 'grants']];
        yield 'definitions' => [['$defs', 'filter', 'properties', 'tenant_id']];
        yield 'array items' => [['properties', 'children', 'items', 'properties', 'host_scope_hash']];
    }

    public function testRejectsNumberTypesAndOpenObjectSchemas(): void
    {
        foreach ([
            ['{"properties":{"amount":{"type":["number","null"]}}}', 'non_integer_number'],
            ['{"properties":{"detail":{"type":"object"}}}', 'open_object_schema'],
            ['{"properties":{"detail":{"type":"string","description":"Invisible\u200B character"}}}', 'invalid_tool_description'],
        ] as [$schema, $message]) {
            try {
                $this->registry()->register(self::descriptor(json_decode($schema, flags: JSON_THROW_ON_ERROR)));
                self::fail('Unsafe schema registered');
            } catch (McpFailure $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
    }

    public function testCanonicalDigestAndDuplicateRegistration(): void
    {
        $registry = $this->registry();
        $descriptor = self::descriptor((object) ['properties' => new stdClass()]);
        $registry->register($descriptor);
        $tool = $registry->tools()['sales_find_items'];
        self::assertSame('sha-256:'.hash('sha256', (new JcsCanonicalizer())->canonicalize(json_encode($descriptor))), $tool->contractHash);
        self::assertSame('{}', json_encode($tool->schema()->properties));
        $this->expectExceptionMessage('invalid_wire_tool_name');
        $registry->register($descriptor);
    }

    public function testRejectsThreeSegmentOrDottedOrReservedPrefixNames(): void
    {
        foreach (['crm.deals.delete', 'sales.move_deal_stage', 'mcp__secret', str_repeat('a', 65)] as $badName) {
            $tool = self::descriptor(new stdClass());
            $tool->name = $badName;
            try {
                $this->registry()->register($tool);
                self::fail("Invalid MCP tool name {$badName} was accepted.");
            } catch (McpFailure $error) {
                self::assertSame('invalid_canonical_tool_name', $error->getMessage());
            }
        }
    }

    public function testValidatesComposedAndReferencedArgumentsWithObjectIdentity(): void
    {
        $schema = json_decode(<<<'JSON'
            {"properties":{"filter":{"$ref":"#/$defs/filter"}},"required":["filter"],
            "$defs":{"filter":{"type":"object","additionalProperties":false,"properties":{"number":{"oneOf":[{"type":"integer"},{"type":"null"}]}}}}}
            JSON, flags: JSON_THROW_ON_ERROR);
        $registry = $this->registry();
        $registry->register(self::descriptor($schema));
        $tool = $registry->tools()['sales_find_items'];
        $validator = new ToolSchemaValidator();
        $validator->validate((object) ['filter' => (object) ['number' => 12]], $tool->schema());
        $validator->validate((object) ['filter' => new stdClass()], $tool->schema());
        $this->expectExceptionMessage('invalid_tool_arguments');
        $validator->validate((object) ['filter' => []], $tool->schema());
    }

    private function registry(): CanonicalToolRegistry
    {
        return new CanonicalToolRegistry(new ToolSchemaValidator(), new WireCanonicalJson(new JcsCanonicalizer()));
    }

    private static function descriptor(stdClass $schema): stdClass
    {
        return (object) [
            'name' => 'sales_find_items',
            'x-flexcrm-logical-tool' => 'crm.find_items',
            'description' => 'Find items available to the active caller.',
            'risk_class' => 'read',
            'required_capability' => 'sales.item.view',
            'input_schema' => (object) (get_object_vars($schema) + ['type' => 'object', 'additionalProperties' => false]),
        ];
    }
}
