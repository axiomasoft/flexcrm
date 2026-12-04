<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Feed;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Runtime\Operations\BoundarySchemaPolicy;
use FlexChassis\Runtime\Operations\RecursiveBoundarySchemaValidator;
use FlexCrm\Modules\Audit\AuditModuleManifest;
use FlexCrm\Modules\Feed\FeedModuleManifest;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;

$repoRoot = dirname(__DIR__, 4);
if (! class_exists(SdkManifestBridge::class)) {
    require_once $repoRoot.'/tools/src/Manifest/SdkManifestBridge.php';
}
if (! function_exists('Illuminate\Filesystem\join_paths') || ! function_exists('Illuminate\Support\value') || ! function_exists('laravel_cloud')) {
    $laravelRoot = dirname((string) (new ReflectionClass(Application::class))->getFileName(), 2);
    foreach (['/Collections/functions.php', '/Collections/helpers.php', '/Filesystem/functions.php', '/Foundation/helpers.php', '/Support/functions.php', '/Support/helpers.php'] as $helper) {
        if (is_file($laravelRoot.$helper)) {
            require_once $laravelRoot.$helper;
        }
    }
}

final class FeedContractQualificationTest extends TestCase
{
    public function testFrozenMcpDescriptorsMatchContributorsAndCanonicalHashes(): void
    {
        $root = dirname(__DIR__, 4);
        $raw = (string) file_get_contents($root.'/contracts/feed/mcp-tools.json');
        $catalog = json_decode($raw, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $catalog);
        self::assertSame(2, $catalog->schema_version);
        self::assertSame('feed', $catalog->cell);
        self::assertSame(
            SdkManifestBridge::AOT_ED25519_PUBLIC_KEYRING[$catalog->ed25519_key_id] ?? null,
            $catalog->ed25519_public_key,
        );

        $jcs = new JcsCanonicalizer();
        $unsignedCatalog = clone $catalog;
        unset($unsignedCatalog->ed25519_signature);
        self::assertTrue(sodium_crypto_sign_verify_detached(
            base64_decode((string) $catalog->ed25519_signature, true),
            $jcs->canonicalize(json_encode($unsignedCatalog, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), zeroFloat: true),
            base64_decode((string) $catalog->ed25519_public_key, true),
        ));

        $tools = array_values(array_filter($catalog->tools, static fn (object $tool): bool => $tool->owner_cell === 'feed'));
        self::assertCount(16, $tools);
        $names = array_column($tools, 'name');
        self::assertCount(16, array_unique($names));
        self::assertContains('feed_announcement_acknowledge', $names);

        $boundaryValidator = new RecursiveBoundarySchemaValidator();
        $policy = SdkManifestBridge::defaultBoundaryPolicy();
        $validator = new Validator();
        $schema = json_decode((string) file_get_contents($root.'/contracts/_shared/mcp-tool-descriptor.v2.schema.json'), flags: JSON_THROW_ON_ERROR);

        foreach ($tools as $descriptor) {
            self::assertSame(2, $descriptor->schema_version);
            self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $descriptor->operation_id);
            self::assertNotEmpty($descriptor->required_permissions);
            $unsigned = clone $descriptor;
            unset($unsigned->contract_hash);
            self::assertSame(
                'jcs-sha256-v1:'.hash('sha256', $jcs->canonicalize(json_encode($unsigned, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), zeroFloat: true)),
                $descriptor->contract_hash,
            );
            /** @var array<string, mixed> $inputSchema */
            $inputSchema = json_decode(json_encode($descriptor->input_schema, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            $boundaryValidator->validate($inputSchema, $policy, isInput: true);
            /** @var array<string, mixed> $outputSchema */
            $outputSchema = json_decode(json_encode($descriptor->output_schema, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            $boundaryValidator->validate($outputSchema, $policy, isInput: false);

            $result = $validator->validate($descriptor, $schema);
            self::assertTrue($result->isValid(), $result->error() === null
                ? $descriptor->name
                : $descriptor->name.': '.json_encode((new ErrorFormatter())->format($result->error()), JSON_THROW_ON_ERROR));
        }

        $bridge = new SdkManifestBridge();
        $compiledTools = [];
        foreach ([new FeedModuleManifest(), new AuditModuleManifest()] as $manifest) {
            $spec = $bridge->bridgeModuleManifest($manifest);
            foreach ($spec->operations as $op) {
                if (is_array($op->mcp) && isset($op->mcp['name'])) {
                    $compiledTools[] = (string) $op->mcp['name'];
                }
            }
        }
        sort($compiledTools, SORT_STRING);
        $sortedNames = $names;
        sort($sortedNames, SORT_STRING);
        self::assertSame($compiledTools, $sortedNames);
    }

    public function testWireConsumersMatchTheServiceManifest(): void
    {
        $root = dirname(__DIR__, 4);
        $service = json_decode((string) file_get_contents($root.'/apps/feed/service.json'), true, flags: JSON_THROW_ON_ERROR);
        $wire = json_decode((string) file_get_contents($root.'/contracts/feed/wire.json'), true, flags: JSON_THROW_ON_ERROR);
        $inbound = array_filter($wire['operations'], static fn (array $op): bool => ($op['owner_cell'] ?? null) === 'feed');
        self::assertEqualsCanonicalizing($service['provides']['http'], array_column($inbound, 'name'));
        $outbound = array_filter($wire['operations'], static fn (array $op): bool =>
            in_array('feed', $op['consumer_cells'] ?? [], true));
        self::assertEqualsCanonicalizing($service['consumes']['http'], array_column($outbound, 'name'));
    }

    public function testRoutesExposeErasureThroughRestAndWire(): void
    {
        $previous = Application::getInstance();
        $app = new Application(dirname(__DIR__, 2));
        try {
            $app->instance('config', new Repository());
            $router = $app->make(Router::class);
            $router->prefix('api')->group(dirname(__DIR__, 2).'/routes/api.php');
            $id = '0194f3a0-0004-7000-8000-000000000005';
            foreach ([
                ['/api/v1/erasure/requests/'.$id, 'GET', 'ErasureController@job'],
                ['/internal/v1/erasure/erase-subject-data', 'POST', 'EraseSubjectWireController@__invoke'],
            ] as [$path, $method, $action]) {
                $route = $router->getRoutes()->match(Request::create($path, $method));
                self::assertStringEndsWith($action, $route->getActionName());
            }
        } finally {
            Application::setInstance($previous);
        }
    }
}
