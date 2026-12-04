<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Crm\Contract;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Runtime\Operations\RecursiveBoundarySchemaValidator;
use FlexCrm\Modules\Sales\Presentation\Mcp\CrmToolPermissions;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use InvalidArgumentException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

$repoRoot = dirname(__DIR__, 4);
require_once $repoRoot.'/packages/runtime/src/bootstrap.php';
require_once $repoRoot.'/modules/crm/Sales/src/Presentation/Mcp/CrmToolPermissions.php';
if (! class_exists(SdkManifestBridge::class)) {
    require_once $repoRoot.'/tools/src/Manifest/SdkManifestBridge.php';
}

final class CrmCoreMcpDescriptorLintTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../../..';

    public function testPublishedCatalogExportsExactlyTheExpectedDescriptors(): void
    {
        $canonicalizer = new JcsCanonicalizer();
        $raw = file_get_contents(self::ROOT.'/contracts/crm/mcp-tools.json');
        self::assertIsString($raw);
        $catalog = json_decode($raw, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $catalog);
        self::assertSame(2, $catalog->schema_version);
        self::assertSame('crm', $catalog->cell);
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

        $byName = [];
        $readCount = 0;
        $autoCount = 0;
        $hitlCount = 0;
        foreach ($catalog->tools as $descriptor) {
            self::assertInstanceOf(stdClass::class, $descriptor);
            $contract = clone $descriptor;
            unset($contract->contract_hash);
            $canonical = $canonicalizer->canonicalize(json_encode($contract, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), zeroFloat: true);
            self::assertSame('jcs-sha256-v1:'.hash('sha256', $canonical), $descriptor->contract_hash);
            $byName[$descriptor->name] = $descriptor;

            match ($descriptor->risk_mode) {
                'read' => ++$readCount,
                'mutate_auto' => ++$autoCount,
                'mutate_hitl' => ++$hitlCount,
                default => self::fail('Unexpected risk_mode '.$descriptor->risk_mode),
            };
        }

        self::assertCount(177, $byName);
        self::assertSame(81, $readCount);
        self::assertSame(46, $autoCount);
        self::assertSame(50, $hitlCount);
    }

    /** @return iterable<string, array{stdClass}> */
    public static function descriptors(): iterable
    {
        $catalog = json_decode((string) file_get_contents(self::ROOT.'/contracts/crm/mcp-tools.json'), flags: JSON_THROW_ON_ERROR);
        foreach ($catalog->tools as $descriptor) {
            yield $descriptor->name => [$descriptor];
        }
    }

    #[DataProvider('descriptors')]
    public function testDescriptorSchemaRiskAndAuthorization(stdClass $descriptor): void
    {
        self::assertSame(2, $descriptor->schema_version);
        self::assertSame('crm', $descriptor->owner_cell);
        self::assertMatchesRegularExpression('/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/', $descriptor->name);
        self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $descriptor->operation_id);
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

    public function testSchemaRejectsMixedCaseBoundaryFieldsAndFloatMoneyInsideArrayItems(): void
    {
        $validator = new RecursiveBoundarySchemaValidator();
        $policy = SdkManifestBridge::defaultBoundaryPolicy();
        foreach ([
            'Tenant_ID' => 'string', 'acCountId' => 'string', 'COMPANYid' => 'string', 'Actor_Id' => 'string',
            'active_ROLE_Id' => 'string', 'Scope' => 'string', 'Grants' => 'string', 'Host_Scope_Hash' => 'string',
            'amount_minor' => 'number',
        ] as $field => $type) {
            $schema = [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'nested' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => [$field => ['type' => $type]],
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
            self::assertTrue($caught, 'Expected boundary/float rejection for '.$field);
        }
    }

    public function testTargetSpecificPermissionsAndConjunctiveGrantsAreResolvedFromValidatedArguments(): void
    {
        $tools = iterator_to_array(self::descriptors());
        self::assertSame(['sales.company.edit', 'sales.contact.edit'], CrmToolPermissions::forArguments($tools['sales_log_activity'][0],
            (object) ['targets' => [(object) ['entity_type' => 'company'], (object) ['entity_type' => 'contact']]]));
        self::assertSame(['sales.company.edit', 'sales.company.delete'], CrmToolPermissions::forArguments($tools['sales_merge_entities'][0],
            (object) ['entity_type' => 'company']));
        self::assertSame(['sales.deal.edit', 'commerce.quote.view'], CrmToolPermissions::forArguments($tools['commerce_create_quote_from_deal'][0],
            new stdClass()));
        self::assertSame(['smart_process.tickets.move_stage'], CrmToolPermissions::forArguments($tools['sp_move_stage'][0],
            (object) ['slug' => 'tickets']));
        $this->expectException(InvalidArgumentException::class);
        CrmToolPermissions::forArguments($tools['sp_move_stage'][0], (object) ['slug' => 'entity']);
    }
}
