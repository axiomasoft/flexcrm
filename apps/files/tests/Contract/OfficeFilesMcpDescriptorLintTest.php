<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Contract;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Runtime\Operations\RecursiveBoundarySchemaValidator;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use InvalidArgumentException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

$repoRoot = dirname(__DIR__, 4);
require_once $repoRoot.'/packages/runtime/src/bootstrap.php';
if (! class_exists(SdkManifestBridge::class)) {
    require_once $repoRoot.'/tools/src/Manifest/SdkManifestBridge.php';
}

final class OfficeFilesMcpDescriptorLintTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../../..';

    /** @var array<string, string> */
    private const array EXPECTED_RISK_MODES = [
        'files_search_nodes' => 'read',
        'files_list_folder' => 'read',
        'files_get_node_meta' => 'read',
        'files_ensure_entity_drive' => 'mutate_auto',
        'files_create_folder' => 'mutate_auto',
        'files_promote_from_personal_drive' => 'mutate_auto',
        'files_move_node' => 'mutate_hitl',
        'files_update_node_grant' => 'mutate_hitl',
        'files_place_legal_hold' => 'mutate_hitl',
        'files_release_legal_hold' => 'mutate_hitl',
        'office_search_content' => 'read',
        'office_describe_document' => 'read',
        'office_read_document_excerpt' => 'read',
        'office_get_proposal_status' => 'read',
        'office_list_comments' => 'read',
        'office_propose_document_edit' => 'mutate_auto',
        'office_add_comment' => 'mutate_auto',
        'office_commit_document_proposal' => 'mutate_hitl',
        'sheets_describe_workbook' => 'read',
        'sheets_read_sheet_range' => 'read',
        'sheets_export_range_csv' => 'mutate_auto',
        'sheets_propose_formula_or_values' => 'mutate_hitl',
        'templates_list_templates' => 'read',
        'templates_describe_template_variables' => 'read',
        'templates_render_template_from_entity' => 'mutate_hitl',
    ];

    public function testPublishedCatalogExportsExactlyTheExpectedDescriptors(): void
    {
        $canonicalizer = new JcsCanonicalizer();
        $raw = file_get_contents(self::ROOT.'/contracts/files/mcp-tools.json');
        self::assertIsString($raw);
        $catalog = json_decode($raw, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $catalog);
        self::assertSame(2, $catalog->schema_version);
        self::assertSame('files', $catalog->cell);
        self::assertSame(
            SdkManifestBridge::AOT_ED25519_PUBLIC_KEYRING[$catalog->ed25519_key_id] ?? null,
            $catalog->ed25519_public_key,
        );
        $unsigned = clone $catalog;
        unset($unsigned->ed25519_signature);
        self::assertTrue(sodium_crypto_sign_verify_detached(
            base64_decode((string) $catalog->ed25519_signature, true),
            $canonicalizer->canonicalize(json_encode($unsigned, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), zeroFloat: true),
            base64_decode((string) $catalog->ed25519_public_key, true),
        ));

        $published = [];
        foreach ($catalog->tools as $definition) {
            self::assertInstanceOf(stdClass::class, $definition);
            $contract = clone $definition;
            unset($contract->contract_hash);
            $canonical = $canonicalizer->canonicalize(json_encode($contract, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), zeroFloat: true);
            self::assertSame('jcs-sha256-v1:'.hash('sha256', $canonical), $definition->contract_hash);
            $published[$definition->name] = $definition;
        }

        self::assertCount(25, $published);
        $expectedNames = array_keys(self::EXPECTED_RISK_MODES);
        sort($expectedNames, SORT_STRING);
        $actualNames = array_keys($published);
        sort($actualNames, SORT_STRING);
        self::assertSame($expectedNames, $actualNames);
    }

    /** @return iterable<string, array{stdClass}> */
    public static function descriptors(): iterable
    {
        $path = self::ROOT.'/contracts/files/mcp-tools.json';
        $catalog = json_decode((string) file_get_contents($path), flags: JSON_THROW_ON_ERROR);
        foreach ($catalog->tools as $descriptor) {
            yield $descriptor->name => [$descriptor];
        }
    }

    #[DataProvider('descriptors')]
    public function testPublishedDescriptorConformsToSchemaAndAuthorizationRules(stdClass $descriptor): void
    {
        self::assertSame(2, $descriptor->schema_version);
        self::assertMatchesRegularExpression('/\A(?:files|office|sheets|templates)_[a-z][a-z0-9_]+\z/D', $descriptor->name);
        self::assertSame('files', $descriptor->owner_cell);
        self::assertSame(self::EXPECTED_RISK_MODES[$descriptor->name], $descriptor->risk_mode);
        self::assertNotEmpty($descriptor->required_permissions);
        foreach ($descriptor->required_permissions as $perm) {
            self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $perm);
        }
        $confirmed = $descriptor->risk_mode === 'mutate_hitl';
        self::assertSame($confirmed ? 'required' : 'none', $descriptor->confirmation_policy->mode);
        self::assertSame($confirmed ? 300 : null, $descriptor->confirmation_policy->ttl_seconds);

        $boundaryValidator = new RecursiveBoundarySchemaValidator();
        $policy = SdkManifestBridge::defaultBoundaryPolicy();
        /** @var array<string, mixed> $inputSchema */
        $inputSchema = json_decode(json_encode($descriptor->input_schema, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $boundaryValidator->validate($inputSchema, $policy, isInput: true);
        /** @var array<string, mixed> $outputSchema */
        $outputSchema = json_decode(json_encode($descriptor->output_schema, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $boundaryValidator->validate($outputSchema, $policy, isInput: false);

        $schema = json_decode((string) file_get_contents(self::ROOT.'/contracts/_shared/mcp-tool-descriptor.v2.schema.json'), flags: JSON_THROW_ON_ERROR);
        $result = (new Validator())->validate($descriptor, $schema);
        self::assertTrue($result->isValid(), $result->error() === null
            ? $descriptor->name
            : $descriptor->name.': '.json_encode((new ErrorFormatter())->format($result->error()), JSON_THROW_ON_ERROR));
    }

    public function testSchemaRejectsNestedMixedCaseBoundaryAndFloatMoney(): void
    {
        $validator = new RecursiveBoundarySchemaValidator();
        $policy = SdkManifestBridge::defaultBoundaryPolicy();
        foreach (['Company_ID' => ['type' => 'string'], 'amount_minor' => ['type' => 'number']] as $key => $field) {
            $schema = [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'nest' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => [$key => $field],
                        ],
                    ],
                ],
            ];
            $caught = false;
            try {
                $validator->validate($schema, $policy);
            } catch (InvalidArgumentException) {
                $caught = true;
            }
            self::assertTrue($caught, 'Expected validator to reject '.$key);
        }
    }
}
