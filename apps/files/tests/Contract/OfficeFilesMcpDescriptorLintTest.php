<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Contract;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\DocumentVault\Presentation\Mcp\FilesMcpToolContributor;
use Illuminate\Contracts\Foundation\Application;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

require_once dirname(__DIR__, 4).'/packages/runtime/src/bootstrap.php';
require_once dirname(__DIR__, 4).'/modules/files/DocumentVault/src/Presentation/Mcp/FilesMcpToolContributor.php';

final class OfficeFilesMcpDescriptorLintTest extends TestCase
{
    private const ROOT = __DIR__.'/../../../..';

    private const RISK = [
        'office.commit_patch' => 'mutate_irreversible',
        'office.describe_document' => 'read',
        'office.get_proposal_status' => 'read',
        'office.prepare_patch' => 'mutate_reversible',
        'office.read_blocks' => 'read',
        'office.search_content' => 'read',
        'office.verify_proposal' => 'read',
        'vaulter.create_folder' => 'mutate_reversible',
        'vaulter.propose_document_edit' => 'mutate_reversible',
        'vaulter.read_document_excerpt' => 'read',
        'vaulter.read_sheet_range' => 'read',
        'vaulter.render_template' => 'mutate_reversible',
        'vaulter.search_nodes' => 'read',
        'vaulter.update_node_grant' => 'mutate_irreversible',
    ];

    private const CONFIRMED = ['office.commit_patch', 'vaulter.create_folder', 'vaulter.render_template', 'vaulter.update_node_grant'];

    public function testContributorExportsExactlyThePublishedDescriptors(): void
    {
        $app = $this->createStub(Application::class);
        $app->method('basePath')->willReturnCallback(static fn (string $path): string => self::ROOT.'/apps/files/'.$path);
        $catalog = new FilesMcpToolContributor($app, new JcsCanonicalizer());
        $published = $catalog->descriptors();

        self::assertSame(array_keys(self::RISK), array_keys(array_intersect_key(self::RISK, $published)));
        self::assertCount(14, $published);
        self::assertCount(7, array_filter(array_keys($published), static fn (string $name): bool => str_starts_with($name, 'vaulter.')));
        self::assertCount(7, array_filter(array_keys($published), static fn (string $name): bool => str_starts_with($name, 'office.')));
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
        self::assertMatchesRegularExpression('/\A(?:vaulter|office)\.[a-z][a-z0-9_]+\z/D', $descriptor->name);
        self::assertSame(str_replace('.', '_', $descriptor->name), $descriptor->wire_name);
        self::assertSame(self::RISK[$descriptor->name], $descriptor->risk_class);
        $confirmed = in_array($descriptor->name, self::CONFIRMED, true);
        self::assertSame($confirmed, $descriptor->requires_confirmation);
        self::assertSame($confirmed, $descriptor->idempotency_required);
        self::assertSame($confirmed ? 300 : null, $descriptor->confirmation_ttl_seconds);
        self::assertStringStartsWith('office_files.', $descriptor->required_capability);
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
        return file_get_contents(self::ROOT.'/plan/examples/contracts/mcp-tool-descriptor.schema.json');
    }
}
