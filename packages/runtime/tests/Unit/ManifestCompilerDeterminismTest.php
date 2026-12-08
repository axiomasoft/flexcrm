<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\Operations\BoundarySchemaPolicy;
use FlexChassis\Runtime\Operations\CompiledModuleSpec;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexChassis\Runtime\Operations\ManifestCompilerConfig;
use FlexChassis\Runtime\Operations\SchemaCompiler;
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\ModuleManifest;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

if (! interface_exists(ModuleManifest::class) && is_file(dirname(__DIR__, 4).'/vendor/autoload.php')) {
    require_once dirname(__DIR__, 4).'/vendor/autoload.php';
}
if (! class_exists(SdkManifestBridge::class)) {
    require_once dirname(__DIR__, 4).'/tools/src/Manifest/SdkManifestBridge.php';
}

final readonly class BridgeMoveDealInput
{
    public function __construct(
        public string $dealId,
        public string $stageCode,
    ) {}
}

final readonly class BridgeMoveDealOutput
{
    public function __construct(
        public string $dealId,
        public bool $moved,
    ) {}
}

#[Operation(
    id: 'sales.deals.move_stage',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    summary: 'Move a deal to a target pipeline stage.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/deals/move-stage')]
#[ExposeWire(path: '/internal/v1/sales/deals/move-stage', allowedCallers: ['ai', 'central'], mutation: true)]
#[ExposeMcp(name: 'sales_move_deal_stage', description: 'Move deal stage safely.', idempotentHint: true)]
#[RequiresEntitlement(appSlot: 'plan:base', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'sales.deals.update', resourceParam: 'dealId', entityType: 'sales.deal')]
final readonly class BridgeMoveDealAction
{
    #[\NoDiscard]
    public function execute(BridgeMoveDealInput $input): BridgeMoveDealOutput
    {
        return new BridgeMoveDealOutput($input->dealId, $input->stageCode !== '');
    }
}

final readonly class BridgeSalesPermissions implements PermissionCatalogContributor
{
    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'sales.deals.update',
                domain: 'sales',
                title: 'Update Deals',
                description: 'Allows updating deal stages and attributes.',
            ),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [];
    }
}

final readonly class BridgeSalesManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'sales';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-sales';
    }

    public function ownedSchemas(): array
    {
        return ['sales'];
    }

    public function operationClasses(): array
    {
        return [BridgeMoveDealAction::class];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return null;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [BridgeSalesPermissions::class];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }
}

final class ManifestCompilerDeterminismTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/manifest-compiler-test-'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);

        if (! class_exists(SdkManifestBridge::class)) {
            require_once dirname(__DIR__, 4).'/tools/src/Manifest/SdkManifestBridge.php';
        }
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    public function testShuffledModulesAndOperationsProduceByteIdenticalArtifactsAndLoadablePhpArray(): void
    {
        $compiler = new ManifestCompiler();

        $opCreateOrder = $this->makeOperation(
            id: 'orders.items.create',
            restMethod: 'POST',
            restPath: '/api/v1/orders/create',
            wirePath: '/internal/v1/orders/items/create',
            mcpName: 'orders_create_item',
            wireCallers: ['ai', 'central'],
        );
        $opArchiveOrder = $this->makeOperation(
            id: 'orders.items.archive',
            restMethod: 'POST',
            restPath: '/api/v1/orders/archive',
            wirePath: '/internal/v1/orders/items/archive',
            mcpName: 'orders_archive_item',
            wireCallers: ['central', 'ai'],
        );

        $opListTasks = $this->makeOperation(
            id: 'tasks.items.list',
            restMethod: 'GET',
            restPath: '/api/v1/tasks/list',
            wirePath: '/internal/v1/tasks/items/list',
            mcpName: 'tasks_list_items',
            mutation: false,
            wireCallers: ['ai'],
        );

        $modOrdersRun1 = new CompiledModuleSpec(
            moduleSlug: 'orders',
            cellId: 'alpha',
            composerPackage: 'vendor/mod-orders',
            ownedSchemas: ['orders_ext', 'orders'],
            operations: [$opCreateOrder, $opArchiveOrder],
            permissionKeys: ['orders.items.write', 'orders.items.read'],
            eventConsumers: [
                ['consumerName' => 'orders.on_archived', 'eventType' => 'core.entity.archived.v1', 'handlerClass' => 'App\\Orders\\OnArchived'],
                ['consumerName' => 'orders.on_created', 'eventType' => 'core.entity.created.v1', 'handlerClass' => 'App\\Orders\\OnCreated'],
            ],
        );

        $modTasksRun1 = new CompiledModuleSpec(
            moduleSlug: 'tasks',
            cellId: 'alpha',
            composerPackage: 'vendor/mod-tasks',
            ownedSchemas: ['tasks'],
            operations: [$opListTasks],
            permissionKeys: ['tasks.items.read'],
        );

        // Run 2 reverses module order, operation order, schema order, permission order, and consumer order
        $modOrdersRun2 = new CompiledModuleSpec(
            moduleSlug: 'orders',
            cellId: 'alpha',
            composerPackage: 'vendor/mod-orders',
            ownedSchemas: ['orders', 'orders_ext'],
            operations: [$opArchiveOrder, $opCreateOrder],
            permissionKeys: ['orders.items.read', 'orders.items.write'],
            eventConsumers: [
                ['consumerName' => 'orders.on_created', 'eventType' => 'core.entity.created.v1', 'handlerClass' => 'App\\Orders\\OnCreated'],
                ['consumerName' => 'orders.on_archived', 'eventType' => 'core.entity.archived.v1', 'handlerClass' => 'App\\Orders\\OnArchived'],
            ],
        );

        $cfg1 = new ManifestCompilerConfig(
            cellId: 'alpha',
            contractsOutputDir: $this->tempDir.'/run1/contracts/alpha',
            phpCachePath: $this->tempDir.'/run1/cache/flex_manifest.php',
        );
        $cfg2 = new ManifestCompilerConfig(
            cellId: 'alpha',
            contractsOutputDir: $this->tempDir.'/run2/contracts/alpha',
            phpCachePath: $this->tempDir.'/run2/cache/flex_manifest.php',
        );

        $res1 = $compiler->compile([$modTasksRun1, $modOrdersRun1], $cfg1);
        $res2 = $compiler->compile([$modOrdersRun2, $modTasksRun1], $cfg2);

        self::assertMatchesRegularExpression('/^jcs-sha256-v1:[0-9a-f]{64}$/', $res1->manifestJcsHash);
        self::assertSame($res1->manifestJcsHash, $res2->manifestJcsHash);
        self::assertSame($res1->phpCacheContent, $res2->phpCacheContent);
        self::assertSame($res1->openApiYaml, $res2->openApiYaml);
        self::assertSame($res1->wireJson, $res2->wireJson);
        self::assertSame($res1->asyncApiYaml, $res2->asyncApiYaml);
        self::assertSame($res1->mcpToolsJson, $res2->mcpToolsJson);
        self::assertSame(3, $res1->operationsCount);
        self::assertSame(3, $res1->mcpToolsCount);

        self::assertTrue($compiler->writeArtifacts($res1, $cfg1, false));
        self::assertTrue($compiler->writeArtifacts($res1, $cfg1, true));

        /** @var array<string, mixed> $loaded */
        $loaded = require $cfg1->phpCachePath;
        self::assertIsArray($loaded);
        self::assertSame('alpha', $loaded['cell']);
        self::assertSame($res1->manifestJcsHash, $loaded['manifest_hash']);
        self::assertSame(['orders', 'tasks'], array_keys($loaded['modules']));
        self::assertSame(
            ['orders.items.archive', 'orders.items.create', 'tasks.items.list'],
            array_keys($loaded['operations']),
        );
        self::assertSame(
            ['orders.items.read', 'orders.items.write', 'tasks.items.read'],
            $loaded['permissions'],
        );

        // Drift check fails closed when any contract byte is modified
        file_put_contents($cfg1->contractsOutputDir.'/mcp-tools.json', $res1->mcpToolsJson."\n");
        self::assertFalse($compiler->writeArtifacts($res1, $cfg1, true));
    }

    public function testSdkManifestBridgeCompilesDeclarativeModuleManifestEndToEnd(): void
    {
        $bridge = new SdkManifestBridge();
        $compiler = new ManifestCompiler();

        $config = $bridge->makeCompilerConfig(
            cellId: 'crm',
            contractsOutputDir: $this->tempDir.'/bridge/contracts/crm',
            phpCachePath: $this->tempDir.'/bridge/cache/flex_manifest.php',
        );

        $specs = $bridge->bridgeManifests([new BridgeSalesManifest()], 'crm');
        $result = $compiler->compile($specs, $config);

        self::assertSame(1, $result->operationsCount);
        self::assertSame(1, $result->mcpToolsCount);
        self::assertStringContainsString('sales_move_deal_stage', $result->mcpToolsJson);
        self::assertStringContainsString('/internal/v1/sales/deals/move-stage', $result->wireJson);
        self::assertStringContainsString('/api/v1/sales/deals/move-stage', $result->openApiYaml);

        $mcpDecoded = json_decode($result->mcpToolsJson, false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($mcpDecoded);
        self::assertSame(2, $mcpDecoded->schema_version);
        self::assertSame('crm', $mcpDecoded->cell);
        self::assertSame('flexcrm-aot-v1', $mcpDecoded->ed25519_key_id);
        self::assertSame(
            SdkManifestBridge::AOT_ED25519_PUBLIC_KEYRING['flexcrm-aot-v1'],
            $mcpDecoded->ed25519_public_key,
        );
        self::assertCount(1, $mcpDecoded->tools);
        self::assertSame('sales_move_deal_stage', $mcpDecoded->tools[0]->name);
        self::assertSame('sales.move_deal_stage', $mcpDecoded->tools[0]->{'x-flexcrm-logical-tool'});
    }

    public function testCliRestoresOwnedContractsAndReportsDriftWithoutReadingAnOwnershipMarker(): void
    {
        $root = dirname(__DIR__, 4);
        $fixture = $this->tempDir;
        mkdir($fixture.'/tools/bin', 0700, true);
        mkdir($fixture.'/architecture/manifests', 0700, true);
        mkdir($fixture.'/contracts/files', 0700, true);
        copy($root.'/tools/bin/manifest-compile', $fixture.'/tools/bin/manifest-compile');
        copy($root.'/architecture/manifests/cells.json', $fixture.'/architecture/manifests/cells.json');
        symlink($root.'/packages', $fixture.'/packages');
        symlink($root.'/tools/src', $fixture.'/tools/src');
        symlink($root.'/tools/vendor', $fixture.'/tools/vendor');

        $compile = static fn (string ...$options): Process => new Process(
            [PHP_BINARY, $fixture.'/tools/bin/manifest-compile', '--cell=files', ...$options],
        );
        $authored = $fixture.'/contracts/files/wire.json';
        file_put_contents($authored, '{"audience":"files"}');
        $compile()->mustRun();
        $openApi = $fixture.'/contracts/files/openapi.yaml';
        $asyncApi = $fixture.'/contracts/files/asyncapi.yaml';
        self::assertFileExists($openApi);
        self::assertFileExists($asyncApi);
        unlink($openApi);
        file_put_contents($asyncApi, 'truncated');
        $check = $compile('--check');
        self::assertSame(1, $check->run());
        self::assertStringContainsString('[MISSING] '.$openApi, $check->getErrorOutput());
        self::assertStringContainsString('[MISMATCH] '.$asyncApi, $check->getErrorOutput());

        $compile()->mustRun();
        $compile('--check')->mustRun();
        self::assertSame('{"audience":"files"}', file_get_contents($authored));
    }

    public function testRejectsOperationIdCollisionAcrossModules(): void
    {
        $compiler = new ManifestCompiler();
        $cfg = $this->makeConfig();

        $modA = new CompiledModuleSpec(
            moduleSlug: 'mod-a',
            cellId: 'alpha',
            composerPackage: 'vendor/mod-a',
            operations: [$this->makeOperation('shared.items.mutate', 'POST', '/api/v1/a', '/internal/v1/shared/items/a', 'shared_mutate_a')],
        );
        $modB = new CompiledModuleSpec(
            moduleSlug: 'mod-b',
            cellId: 'alpha',
            composerPackage: 'vendor/mod-b',
            operations: [$this->makeOperation('shared.items.mutate', 'POST', '/api/v1/b', '/internal/v1/shared/items/b', 'shared_mutate_b')],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('shared.items.mutate');
        $_ = $compiler->compile([$modA, $modB], $cfg);
    }

    public function testRejectsPermissionKeyCollisionAcrossModules(): void
    {
        $compiler = new ManifestCompiler();
        $cfg = $this->makeConfig();

        $modA = new CompiledModuleSpec(
            moduleSlug: 'mod-a',
            cellId: 'alpha',
            composerPackage: 'vendor/mod-a',
            permissionKeys: ['shared.resource.manage'],
        );
        $modB = new CompiledModuleSpec(
            moduleSlug: 'mod-b',
            cellId: 'alpha',
            composerPackage: 'vendor/mod-b',
            permissionKeys: ['shared.resource.manage'],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('shared.resource.manage');
        $_ = $compiler->compile([$modA, $modB], $cfg);
    }

    public function testRejectsMcpToolNameAndWireRouteCollisions(): void
    {
        $compiler = new ManifestCompiler();
        $cfg = $this->makeConfig();

        $modMcpCollision = new CompiledModuleSpec(
            moduleSlug: 'mod-mcp',
            cellId: 'alpha',
            composerPackage: 'vendor/mod-mcp',
            operations: [
                $this->makeOperation('alpha.one.run', 'POST', '/api/v1/one', '/internal/v1/alpha/one/run', 'alpha_duplicate_tool'),
                $this->makeOperation('alpha.two.run', 'POST', '/api/v1/two', '/internal/v1/alpha/two/run', 'alpha_duplicate_tool'),
            ],
        );

        try {
            $_ = $compiler->compile([$modMcpCollision], $cfg);
            self::fail('Expected InvalidArgumentException on duplicate MCP tool name.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('alpha_duplicate_tool', $exception->getMessage());
        }

        $modWireCollision = new CompiledModuleSpec(
            moduleSlug: 'mod-wire',
            cellId: 'alpha',
            composerPackage: 'vendor/mod-wire',
            operations: [
                $this->makeOperation('alpha.one.exec', 'POST', '/api/v1/one', '/internal/v1/alpha/shared/exec', 'alpha_one_exec'),
                $this->makeOperation('alpha.two.exec', 'POST', '/api/v1/two', '/internal/v1/alpha/shared/exec', 'alpha_two_exec'),
            ],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/internal/v1/alpha/shared/exec');
        $_ = $compiler->compile([$modWireCollision], $cfg);
    }

    public function testOpenApiHoistsDefsToComponentsSchemasAndEmitsGetHeadParameters(): void
    {
        $schemaCompiler = new SchemaCompiler();
        $policy = new BoundarySchemaPolicy();

        $nestedInputA = [
            '$schema' => SchemaCompiler::DRAFT_2020_12_URI,
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'payload' => ['$ref' => '#/$defs/Detail'],
            ],
            'required' => ['payload'],
            '$defs' => [
                'Detail' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'alpha' => ['type' => 'string'],
                    ],
                    'required' => ['alpha'],
                ],
            ],
        ];
        $nestedOutputA = [
            '$schema' => SchemaCompiler::DRAFT_2020_12_URI,
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'receipt' => ['$ref' => '#/$defs/Receipt'],
            ],
            'required' => ['receipt'],
            '$defs' => [
                'Receipt' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'id' => ['type' => 'string'],
                    ],
                ],
            ],
        ];

        $nestedInputB = [
            '$schema' => SchemaCompiler::DRAFT_2020_12_URI,
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'detail' => ['$ref' => '#/$defs/Detail'],
            ],
            'required' => ['detail'],
            '$defs' => [
                'Detail' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'betaCount' => ['type' => 'integer'],
                    ],
                    'required' => ['betaCount'],
                ],
            ],
        ];

        $getInput = [
            '$schema' => SchemaCompiler::DRAFT_2020_12_URI,
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'dealId' => ['type' => 'string'],
                'includeNotes' => ['type' => 'boolean'],
                'cursor' => ['type' => 'string'],
            ],
            'required' => ['dealId', 'cursor'],
        ];

        $opPostA = new CompiledOperationSpec(
            operationId: 'alpha.one.post',
            handlerClass: 'Vendor\\Module\\PostA',
            inputClass: 'Vendor\\Module\\PostAIn',
            outputClass: 'Vendor\\Module\\PostAOut',
            mutation: true,
            idempotencyPolicy: 'required_jcs_24h',
            hitlPolicy: 'none',
            transactional: true,
            defaultTimeoutMs: 5000,
            rest: ['method' => 'POST', 'path' => '/api/v1/alpha/one', 'version' => 'v1', 'successStatus' => 200, 'middleware' => []],
            inputSchema: $nestedInputA,
            outputSchema: $nestedOutputA,
        );

        $opPostB = new CompiledOperationSpec(
            operationId: 'alpha.two.post',
            handlerClass: 'Vendor\\Module\\PostB',
            inputClass: 'Vendor\\Module\\PostBIn',
            outputClass: 'Vendor\\Module\\PostBOut',
            mutation: true,
            idempotencyPolicy: 'required_jcs_24h',
            hitlPolicy: 'none',
            transactional: true,
            defaultTimeoutMs: 5000,
            rest: ['method' => 'POST', 'path' => '/api/v1/alpha/two', 'version' => 'v1', 'successStatus' => 200, 'middleware' => []],
            inputSchema: $nestedInputB,
            outputSchema: $nestedOutputA,
        );

        $opGet = new CompiledOperationSpec(
            operationId: 'alpha.deals.get',
            handlerClass: 'Vendor\\Module\\GetDeal',
            inputClass: 'Vendor\\Module\\GetDealIn',
            outputClass: 'Vendor\\Module\\GetDealOut',
            mutation: false,
            idempotencyPolicy: 'none',
            hitlPolicy: 'none',
            transactional: false,
            defaultTimeoutMs: 5000,
            rest: ['method' => 'GET', 'path' => '/api/v1/alpha/deals/{dealId}', 'version' => 'v1', 'successStatus' => 200, 'middleware' => []],
            inputSchema: $getInput,
            outputSchema: $nestedOutputA,
        );

        $opHead = new CompiledOperationSpec(
            operationId: 'alpha.deals.head',
            handlerClass: 'Vendor\\Module\\HeadDeal',
            inputClass: 'Vendor\\Module\\HeadDealIn',
            outputClass: 'Vendor\\Module\\HeadDealOut',
            mutation: false,
            idempotencyPolicy: 'none',
            hitlPolicy: 'none',
            transactional: false,
            defaultTimeoutMs: 5000,
            rest: ['method' => 'HEAD', 'path' => '/api/v1/alpha/deals/{dealId}', 'version' => 'v1', 'successStatus' => 200, 'middleware' => []],
            inputSchema: $getInput,
            outputSchema: [],
        );

        $compiler = new ManifestCompiler();
        $result = $compiler->compile([
            new CompiledModuleSpec(
                moduleSlug: 'alpha-mod',
                cellId: 'alpha',
                composerPackage: 'vendor/alpha-mod',
                operations: [$opPostA, $opPostB, $opGet, $opHead],
            ),
        ], $this->makeConfig());

        // Finding 5: Zero dangling #/$defs/ in OpenAPI, hoisted to components/schemas without overwriting Detail
        self::assertStringNotContainsString('#/$defs/', $result->openApiYaml);
        self::assertStringContainsString('components:', $result->openApiYaml);
        self::assertStringContainsString('#/components/schemas/Detail', $result->openApiYaml);
        self::assertStringContainsString('#/components/schemas/Detail_2', $result->openApiYaml);
        self::assertStringContainsString('#/components/schemas/Receipt', $result->openApiYaml);
        self::assertStringContainsString('alpha:', $result->openApiYaml);
        self::assertStringContainsString('betaCount:', $result->openApiYaml);

        // Finding 6: GET and HEAD emit path and query parameters instead of discarding inputSchema
        self::assertStringContainsString('parameters:', $result->openApiYaml);
        self::assertStringContainsString('name: "dealId"', $result->openApiYaml);
        self::assertStringContainsString('in: "path"', $result->openApiYaml);
        self::assertStringContainsString('name: "cursor"', $result->openApiYaml);
        self::assertStringContainsString('in: "query"', $result->openApiYaml);
        self::assertStringContainsString('name: "includeNotes"', $result->openApiYaml);
        self::assertStringContainsString('required: false', $result->openApiYaml);
        unset($schemaCompiler, $policy);
    }

    public function testRejectsStaleOrMismatchedCallerSuppliedContractHash(): void
    {
        $compiler = new ManifestCompiler();
        $cfg = $this->makeConfig();

        $baseline = $this->makeOperation('alpha.hash.check', 'POST', '/api/v1/hash', '/internal/v1/alpha/hash', 'alpha_hash_check');
        $compiled = $compiler->compile([
            new CompiledModuleSpec(
                moduleSlug: 'alpha-hash',
                cellId: 'alpha',
                composerPackage: 'vendor/alpha-hash',
                operations: [$baseline],
            ),
        ], $cfg);

        /** @var array<string, mixed> $wirePayload */
        $wirePayload = json_decode($compiled->wireJson, true, 512, JSON_THROW_ON_ERROR);
        $validHash = (string) $wirePayload['operations']['alpha.hash.check']['contract_hash'];

        // Matching caller-supplied contractHash succeeds
        $matchingOp = new CompiledOperationSpec(
            operationId: $baseline->operationId,
            handlerClass: $baseline->handlerClass,
            inputClass: $baseline->inputClass,
            outputClass: $baseline->outputClass,
            mutation: $baseline->mutation,
            idempotencyPolicy: $baseline->idempotencyPolicy,
            hitlPolicy: $baseline->hitlPolicy,
            transactional: $baseline->transactional,
            defaultTimeoutMs: $baseline->defaultTimeoutMs,
            summary: $baseline->summary,
            rest: $baseline->rest,
            wire: $baseline->wire,
            mcp: $baseline->mcp,
            inputSchema: $baseline->inputSchema,
            outputSchema: $baseline->outputSchema,
            contractHash: $validHash,
        );
        $matchingResult = $compiler->compile([
            new CompiledModuleSpec(
                moduleSlug: 'alpha-hash',
                cellId: 'alpha',
                composerPackage: 'vendor/alpha-hash',
                operations: [$matchingOp],
            ),
        ], $cfg);
        self::assertSame($compiled->manifestJcsHash, $matchingResult->manifestJcsHash);

        // Stale/mismatched contractHash is rejected
        $staleOp = new CompiledOperationSpec(
            operationId: $baseline->operationId,
            handlerClass: $baseline->handlerClass,
            inputClass: $baseline->inputClass,
            outputClass: $baseline->outputClass,
            mutation: $baseline->mutation,
            idempotencyPolicy: $baseline->idempotencyPolicy,
            hitlPolicy: $baseline->hitlPolicy,
            transactional: $baseline->transactional,
            defaultTimeoutMs: $baseline->defaultTimeoutMs,
            summary: $baseline->summary,
            rest: $baseline->rest,
            wire: $baseline->wire,
            mcp: $baseline->mcp,
            inputSchema: $baseline->inputSchema,
            outputSchema: $baseline->outputSchema,
            contractHash: 'jcs-sha256-v1:'.str_repeat('0', 64),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not match computed contract hash');
        $_ = $compiler->compile([
            new CompiledModuleSpec(
                moduleSlug: 'alpha-hash',
                cellId: 'alpha',
                composerPackage: 'vendor/alpha-hash',
                operations: [$staleOp],
            ),
        ], $cfg);
    }

    public function testDiscoverCellManifestsAdmitsStandaloneFederatedModuleContract(): void
    {
        $fakeRepo = $this->tempDir.'/fake-repo';
        $fedSrcDir = $fakeRepo.'/modules/crm/ifina/src';
        mkdir($fedSrcDir, 0700, true);

        $permFile = $fedSrcDir.'/IfinaTestPermissions.php';
        file_put_contents($permFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Fixtures\FederatedDiscovery;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;

final readonly class IfinaTestPermissions implements PermissionCatalogContributor
{
    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'ifina.ledger.read',
                domain: 'ifina',
                title: 'Read iFina Ledger',
                description: 'Read federated accounting ledger.',
            ),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [];
    }
}
PHP);

        $contractFile = $fedSrcDir.'/IfinaFederatedContract.php';
        file_put_contents($contractFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Fixtures\FederatedDiscovery;

use FlexCrm\Sdk\FederatedModuleContract;
use FlexCrm\Sdk\Placements\AppPlacementDescriptor;
use FlexCrm\Sdk\Placements\PlacementSlot;
use FlexCrm\Sdk\Placements\PlacementSurfaceMode;

require_once __DIR__.'/IfinaTestPermissions.php';

final readonly class IfinaFederatedContract implements FederatedModuleContract
{
    public function appSlug(): string
    {
        return 'ifina_app';
    }

    public function displayName(): string
    {
        return 'iFina';
    }

    public function trustTier(): string
    {
        return 'first_party_sibling';
    }

    public function tariffSlot(): string
    {
        return 'app:accounting';
    }

    public function requiresPersonalAppSeat(): bool
    {
        return true;
    }

    public function permissions(): ?object
    {
        return new IfinaTestPermissions();
    }

    public function settings(): ?object
    {
        return null;
    }

    public function federatedEntities(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [
            new AppPlacementDescriptor(
                placementId: 'ifina.sidebar.accounting',
                appSlug: 'ifina_app',
                slot: PlacementSlot::LEFT_NAV_APPS,
                surfaceMode: PlacementSurfaceMode::SANDBOXED_IFRAME,
                title: 'Accounting',
                entrypoint: 'https://ifina.example.test/embed',
                requiredAppSlot: 'app:accounting',
                requiredPermission: 'ifina.ledger.read',
            ),
        ];
    }

    public function pinnedMcpTools(): array
    {
        return [];
    }
}
PHP);

        $bridge = new SdkManifestBridge();
        $discovered = $bridge->discoverCellManifests($fakeRepo, 'crm');

        self::assertCount(1, $discovered);
        self::assertSame('ifina-app', $discovered[0]->moduleSlug);
        self::assertSame(['ifina.ledger.read'], $discovered[0]->permissionKeys);
        self::assertCount(1, $discovered[0]->placements);
        self::assertSame('ifina.sidebar.accounting', $discovered[0]->placements[0]['placementId']);

        // Colliding permission key with another module must be caught by ManifestCompiler
        $compiler = new ManifestCompiler();
        $cfg = $bridge->makeCompilerConfig('crm', $this->tempDir.'/fed-contracts', $this->tempDir.'/fed-cache/manifest.php');

        $collidingModule = new CompiledModuleSpec(
            moduleSlug: 'other-crm-mod',
            cellId: 'crm',
            composerPackage: 'flexcrm/other',
            permissionKeys: ['ifina.ledger.read'],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ifina.ledger.read');
        $_ = $compiler->compile([$discovered[0], $collidingModule], $cfg);
    }

    private function makeConfig(): ManifestCompilerConfig
    {
        return new ManifestCompilerConfig(
            cellId: 'alpha',
            contractsOutputDir: $this->tempDir.'/contracts',
            phpCachePath: $this->tempDir.'/cache/flex_manifest.php',
            boundaryPolicy: new BoundarySchemaPolicy(),
        );
    }

    /**
     * @param list<string> $wireCallers
     */
    private function makeOperation(
        string $id,
        string $restMethod,
        string $restPath,
        string $wirePath,
        string $mcpName,
        bool $mutation = true,
        array $wireCallers = ['ai'],
    ): CompiledOperationSpec {
        return new CompiledOperationSpec(
            operationId: $id,
            handlerClass: 'Vendor\\Module\\Handler',
            inputClass: 'Vendor\\Module\\Input',
            outputClass: 'Vendor\\Module\\Output',
            mutation: $mutation,
            idempotencyPolicy: $mutation ? 'required_jcs_24h' : 'none',
            hitlPolicy: 'none',
            transactional: true,
            defaultTimeoutMs: 5000,
            summary: 'Summary for '.$id,
            rest: [
                'method' => $restMethod,
                'path' => $restPath,
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            wire: [
                'method' => 'POST',
                'path' => $wirePath,
                'allowedCallers' => $wireCallers,
                'mutation' => $mutation,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            mcp: [
                'name' => $mcpName,
                'description' => 'MCP tool for '.$id,
                'readOnlyHint' => ! $mutation,
                'destructiveHint' => false,
                'idempotentHint' => $mutation,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            inputSchema: [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'recordId' => ['type' => 'string'],
                ],
                'required' => ['recordId'],
            ],
            outputSchema: [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                ],
                'required' => ['ok'],
            ],
        );
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir.'/'.$entry;
            if (is_dir($full) && ! is_link($full)) {
                $this->removeDirectory($full);
            } else {
                @unlink($full);
            }
        }

        @rmdir($dir);
    }
}
