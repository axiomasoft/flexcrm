<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Contract;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

require_once dirname(__DIR__, 4).'/packages/runtime/src/bootstrap.php';

final class OfficeFilesMcpDescriptorLintTest extends TestCase
{
    private const ROOT = __DIR__.'/../../../..';

    private const RISK = [
        'office_commit_patch' => 'mutate_irreversible',
        'office_describe_document' => 'read',
        'office_get_proposal_status' => 'read',
        'office_prepare_patch' => 'mutate_reversible',
        'office_read_blocks' => 'read',
        'office_search_content' => 'read',
        'office_verify_proposal' => 'read',
        'files_create_folder' => 'mutate_reversible',
        'files_propose_document_edit' => 'mutate_reversible',
        'files_read_document_excerpt' => 'read',
        'files_read_sheet_range' => 'read',
        'files_render_template' => 'mutate_reversible',
        'files_search_nodes' => 'read',
        'files_update_node_grant' => 'mutate_irreversible',
    ];

    private const CONFIRMED = ['office_commit_patch', 'files_create_folder', 'files_render_template', 'files_update_node_grant'];

    public function testPublishedCatalogExportsExactlyTheExpectedDescriptors(): void
    {
        $canonicalizer = new JcsCanonicalizer();
        $raw = file_get_contents(self::ROOT.'/contracts/files/mcp-tools.json');
        self::assertIsString($raw);
        $descriptors = json_decode($canonicalizer->canonicalize($raw, zeroFloat: true), flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($descriptors);

        $published = [];
        foreach ($descriptors as $definition) {
            self::assertInstanceOf(stdClass::class, $definition);
            $contract = clone $definition;
            unset($contract->contract_hash);
            $canonical = $canonicalizer->canonicalize(json_encode($contract, JSON_THROW_ON_ERROR), zeroFloat: true);
            self::assertSame('sha-256:'.hash('sha256', $canonical), $definition->contract_hash);
            $published[$definition->name] = $definition;
        }

        self::assertSame(array_keys(self::RISK), array_keys(array_intersect_key(self::RISK, $published)));
        self::assertCount(14, $published);
        self::assertCount(7, array_filter(array_keys($published), static fn (string $name): bool => str_starts_with($name, 'files_')));
        self::assertCount(7, array_filter(array_keys($published), static fn (string $name): bool => str_starts_with($name, 'office_')));
    }

    /** @return iterable<string, array{stdClass}> */
    public static function descriptors(): iterable
    {
        $path = self::ROOT.'/contracts/files/mcp-tools.json';
        $catalog = json_decode(file_get_contents($path), flags: JSON_THROW_ON_ERROR);
        foreach ($catalog as $descriptor) {
            yield $descriptor->name => [$descriptor];
        }
    }

    #[DataProvider('descriptors')]
    public function testPublishedDescriptorConformsToSchemaAndAuthorizationRules(stdClass $descriptor): void
    {
        $result = (new Validator())->validate($descriptor, self::schema());
        self::assertTrue($result->isValid(), $result->error() === null
            ? '' : json_encode((new ErrorFormatter())->format($result->error()), JSON_THROW_ON_ERROR));
        self::assertMatchesRegularExpression('/\A(?:files|office)_[a-z][a-z0-9_]+\z/D', $descriptor->name);
        self::assertSame($descriptor->name, $descriptor->wire_name);
        self::assertSame(self::RISK[$descriptor->name], $descriptor->risk_class);
        $confirmed = in_array($descriptor->name, self::CONFIRMED, true);
        self::assertSame($confirmed, $descriptor->requires_confirmation);
        self::assertSame($confirmed, $descriptor->idempotency_required);
        self::assertSame($confirmed ? 300 : null, $descriptor->confirmation_ttl_seconds);
        self::assertStringStartsWith('files.', $descriptor->required_capability);
    }

    public function testSchemaRejectsNestedMixedCaseBoundaryAndFloatMoney(): void
    {
        [, [$descriptor]] = self::firstDescriptor();
        $validator = new Validator();
        $schema = self::schema();
        foreach (['Company_ID' => (object) ['type' => 'string'], 'amount_minor' => (object) ['type' => 'number']] as $key => $field) {
            $candidate = json_decode(json_encode($descriptor, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
            $candidate->input_schema->properties->nest = (object) [
                'type' => 'array',
                'items' => (object) [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => (object) [$key => $field],
                ],
            ];
            self::assertFalse($validator->validate($candidate, $schema)->isValid(), $key);
        }
    }

    /** @return array{string, array{stdClass}} */
    private static function firstDescriptor(): array
    {
        foreach (self::descriptors() as $name => $descriptor) {
            return [$name, $descriptor];
        }

        self::fail('MCP catalog contains no descriptors.');
    }

    private static function schema(): string
    {
        $schema = json_decode(file_get_contents(self::ROOT.'/plan/examples/contracts/mcp-tool-descriptor.schema.json'), true, flags: JSON_THROW_ON_ERROR);
        $schema['properties']['name']['pattern'] = '^(?!mcp__)[a-z][a-z0-9_]{2,63}$';
        $schema['properties']['wire_name']['pattern'] = '^(?!mcp__)[a-z][a-z0-9_]{2,63}$';
        $schema['properties']['x-flexcrm-logical-tool'] = ['type' => 'string', 'maxLength' => 64];

        return json_encode($schema, JSON_THROW_ON_ERROR);
    }
}
