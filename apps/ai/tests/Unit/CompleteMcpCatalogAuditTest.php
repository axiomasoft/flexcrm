<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Ai\Unit;

use FilesystemIterator;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\Billing\Application\Actions\SyncAifinaAccountingFactsAction;
use FlexCrm\Modules\Billing\Infrastructure\AiFina\AiFinaFederatedManifest;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Infrastructure\RecursiveBoundarySchemaValidator;
use FlexCrm\Modules\McpHub\Infrastructure\StrictJsonLexicalGuard;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use NoDiscard;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RuntimeException;
use SplFileInfo;

final class CompleteMcpCatalogAuditTest extends TestCase
{
    private const array CANONICAL_CELLS = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];

    private const array PLATFORM_RING_MODULES = [
        'organization',
        'access',
        'settings',
        'entity_directory',
        'saved_views',
        'projects',
        'boards',
        'smart_processes',
        'workflows',
        'vertical_host',
    ];

    private const array DOMAIN_RING_MODULES = [
        'sales',
        'tasks',
        'calendar',
        'attendance',
        'commerce',
    ];

    /** @var list<string> */
    private const array BANNED_PREFIXES = ['soc_', 'comms_', 'tsk_', 'cns_', 'att_'];

    /** @var list<string> */
    private const array FORBIDDEN_BOUNDARY_KEYS_NORMALIZED = [
        'tenantid',
        'accountid',
        'companyid',
        'activecompanyid',
        'actorid',
        'actoruserid',
        'activeroleid',
        'scope',
        'grants',
        'hostscopehash',
        'policyepoch',
        'incarnation',
    ];

    private bool $rootAutoloadLoaded = false;

    /** @var ?array<string, list<string>> */
    private ?array $psr4PrefixMap = null;

    #[Test]
    public function auditsAll262McpToolsAcross6CellsAnd2VerticalsWithV2SchemaAndEd25519Signatures(): void
    {
        $root = dirname(__DIR__, 4);
        if (! class_exists(SdkManifestBridge::class)) {
            require_once $root.'/tools/src/Manifest/SdkManifestBridge.php';
        }
        $v2Schema = StrictJsonLexicalGuard::decodeStrictObject(
            (string) file_get_contents($root.'/contracts/_shared/mcp-tool-descriptor.v2.schema.json'),
        );
        self::assertSame(2, $v2Schema['properties']['schema_version']['const']);

        $jcs = new JcsCanonicalizer();
        $canonicalJson = $this->makeCanonicalJson($jcs);
        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), $canonicalJson);
        $boundaryValidator = new RecursiveBoundarySchemaValidator();
        $bridge = new SdkManifestBridge();
        $compiler = new ManifestCompiler();

        $cellTotals = [];
        $cellRiskTotals = [];
        $crmRingTotals = [
            'platform' => ['total' => 0, 'read' => 0, 'mutate_auto' => 0, 'mutate_hitl' => 0],
            'domain' => ['total' => 0, 'read' => 0, 'mutate_auto' => 0, 'mutate_hitl' => 0],
            'construction' => ['total' => 0, 'read' => 0, 'mutate_auto' => 0, 'mutate_hitl' => 0],
            'hospitality' => ['total' => 0, 'read' => 0, 'mutate_auto' => 0, 'mutate_hitl' => 0],
        ];
        $allToolNames = [];
        $allOperationIds = [];
        $pinnedTools = [];
        $observedAuthoritativeKeys = [];
        $reflectedHandlerCount = 0;

        foreach (self::CANONICAL_CELLS as $cell) {
            $contractsDir = $root.'/contracts/'.$cell;
            $path = $contractsDir.'/mcp-tools.json';
            self::assertFileExists($path);

            $raw = (string) file_get_contents($path);
            $compiled = $compiler->compile(
                $bridge->discoverCellManifests($root, $cell),
                $bridge->makeCompilerConfig($cell, $contractsDir, $root.'/apps/'.$cell.'/bootstrap/cache/flex_manifest.php'),
            );
            self::assertSame($raw, $compiled->mcpToolsJson, "ManifestCompiler drift detected on contracts/{$cell}/mcp-tools.json");

            $_ = StreamingJsonLexer::scan($raw, zeroFloat: true);
            /** @var object $catalogObj */
            $catalogObj = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $catalog */
            $catalog = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(2, $catalog['schema_version']);
            self::assertSame($cell, $catalog['cell']);
            self::assertSame('2026-03-26', $catalog['protocol_version']);
            self::assertTrue(is_array($catalog['tools'] ?? null));

            /** @var list<array<string, mixed>> $tools */
            $tools = $catalog['tools'];
            self::assertSame($compiled->manifestJcsHash, $catalog['manifest_hash']);
            self::assertMatchesRegularExpression('/\Ajcs-sha256-v1:[0-9a-f]{64}\z/', (string) $catalog['manifest_hash']);

            // Pin Ed25519 key_id & public key against SdkManifestBridge authoritative AOT keyring BEFORE verifying signature
            $keyId = $catalog['ed25519_key_id'] ?? null;
            self::assertIsString($keyId);
            self::assertSame(SdkManifestBridge::AOT_ED25519_KEY_ID, $keyId);
            self::assertArrayHasKey($keyId, SdkManifestBridge::AOT_ED25519_PUBLIC_KEYRING);
            $authoritativePubKeyB64 = SdkManifestBridge::AOT_ED25519_PUBLIC_KEYRING[$keyId];
            self::assertSame($authoritativePubKeyB64, $catalog['ed25519_public_key'] ?? null);
            $observedAuthoritativeKeys[] = $authoritativePubKeyB64;

            self::assertTrue(is_string($catalog['ed25519_signature'] ?? null));
            $pubBytes = base64_decode($authoritativePubKeyB64, true);
            $sigBytes = base64_decode((string) $catalog['ed25519_signature'], true);
            self::assertIsString($pubBytes);
            self::assertIsString($sigBytes);
            $unsignedCatalogObj = clone $catalogObj;
            unset($unsignedCatalogObj->ed25519_signature);
            $canonicalUnsignedCatalog = $jcs->canonicalizeValue($unsignedCatalogObj, true);
            self::assertTrue(sodium_crypto_sign_verify_detached(
                $sigBytes,
                $canonicalUnsignedCatalog,
                $pubBytes,
            ));

            $cellTotals[$cell] = count($tools);
            $cellRiskTotals[$cell] = ['read' => 0, 'mutate_auto' => 0, 'mutate_hitl' => 0];

            foreach ($tools as $idx => $tool) {
                $this->assertValidV2Descriptor($tool, $v2Schema);
                $boundaryValidator->validateDescriptor($tool);
                $registry->register($catalogObj->tools[$idx]);

                $toolName = (string) $tool['name'];
                $opId = (string) $tool['operation_id'];
                $module = (string) $tool['module'];
                $riskMode = (string) $tool['risk_mode'];
                $fqcn = (string) $tool['handler_fqcn'];

                self::assertSame($cell, $tool['owner_cell']);
                self::assertArrayNotHasKey($toolName, $allToolNames, "Duplicate MCP tool name: {$toolName}");
                self::assertArrayNotHasKey($opId, $allOperationIds, "Duplicate operation_id: {$opId}");
                $allToolNames[$toolName] = true;
                $allOperationIds[$opId] = true;

                foreach (self::BANNED_PREFIXES as $bannedPrefix) {
                    self::assertFalse(
                        str_starts_with($toolName, $bannedPrefix),
                        "Tool {$toolName} uses banned prefix {$bannedPrefix}.",
                    );
                }

                self::assertNotSame('external_egress', $module, 'ExternalEgress must expose 0 MCP tools.');
                self::assertNotSame('provisioning', $module, 'Provisioning must expose 0 MCP tools.');

                if ($tool['pinned'] === true) {
                    $pinnedTools[] = $toolName;
                }

                // Verify JCS contract_hash (preserving {} via stdClass)
                $unsignedObj = clone $catalogObj->tools[$idx];
                unset($unsignedObj->contract_hash);
                $expectedContractHash = 'jcs-sha256-v1:'.hash('sha256', $jcs->canonicalize(json_encode($unsignedObj, JSON_THROW_ON_ERROR), true));
                self::assertSame($expectedContractHash, $tool['contract_hash']);

                // Verify recursive schema invariants (0 boundary fields, 0 float/number) on BOTH input_schema and output_schema
                $this->assertSchemaTreeSafe($tool['input_schema'], true);
                $this->assertSchemaTreeSafe($tool['output_schema'], true);

                // Unconditionally reflect all 262 handler classes
                $this->ensureClassLoaded($fqcn, $root);
                self::assertTrue(class_exists($fqcn), "Missing handler {$fqcn}");
                ++$reflectedHandlerCount;
                $ref = new ReflectionClass($fqcn);
                self::assertNotEmpty($ref->getAttributes(Operation::class), "Missing #[Operation] on {$fqcn}");
                self::assertNotEmpty($ref->getAttributes(ExposeMcp::class), "Missing #[ExposeMcp] on {$fqcn}");
                self::assertTrue($ref->hasMethod('execute'), "Missing execute() on {$fqcn}");
                $execMethod = $ref->getMethod('execute');
                self::assertNotEmpty($execMethod->getAttributes(NoDiscard::class), "Missing #[\\NoDiscard] on {$fqcn}::execute()");

                ++$cellRiskTotals[$cell][$riskMode];

                if ($cell === 'crm') {
                    if (in_array($module, self::PLATFORM_RING_MODULES, true)) {
                        ++$crmRingTotals['platform']['total'];
                        ++$crmRingTotals['platform'][$riskMode];
                    } elseif (in_array($module, self::DOMAIN_RING_MODULES, true)) {
                        ++$crmRingTotals['domain']['total'];
                        ++$crmRingTotals['domain'][$riskMode];
                    } elseif ($module === 'construction' || $module === 'hospitality') {
                        ++$crmRingTotals[$module]['total'];
                        ++$crmRingTotals[$module][$riskMode];
                    } else {
                        self::fail("Unexpected CRM module {$module} on tool {$toolName}");
                    }
                }
            }
        }

        // Exact M15 262-tool breakdown (03-MCP-AND-AI-COMPLETE-CATALOG.md §5)
        self::assertSame(12, $cellTotals['ai']);
        self::assertSame(['read' => 10, 'mutate_auto' => 0, 'mutate_hitl' => 2], $cellRiskTotals['ai']);

        self::assertSame(13, $cellTotals['central']);
        self::assertSame(['read' => 8, 'mutate_auto' => 0, 'mutate_hitl' => 5], $cellRiskTotals['central']);

        self::assertSame(177, $cellTotals['crm']);
        self::assertSame(['total' => 72, 'read' => 36, 'mutate_auto' => 14, 'mutate_hitl' => 22], $crmRingTotals['platform']);
        self::assertSame(['total' => 78, 'read' => 31, 'mutate_auto' => 28, 'mutate_hitl' => 19], $crmRingTotals['domain']);
        self::assertSame(['total' => 17, 'read' => 9, 'mutate_auto' => 2, 'mutate_hitl' => 6], $crmRingTotals['construction']);
        self::assertSame(['total' => 10, 'read' => 5, 'mutate_auto' => 2, 'mutate_hitl' => 3], $crmRingTotals['hospitality']);

        self::assertSame(25, $cellTotals['files']);
        self::assertSame(['read' => 12, 'mutate_auto' => 6, 'mutate_hitl' => 7], $cellRiskTotals['files']);

        self::assertSame(19, $cellTotals['messenger']);
        self::assertSame(['read' => 9, 'mutate_auto' => 7, 'mutate_hitl' => 3], $cellRiskTotals['messenger']);

        self::assertSame(16, $cellTotals['feed']);
        self::assertSame(['read' => 8, 'mutate_auto' => 1, 'mutate_hitl' => 7], $cellRiskTotals['feed']);

        self::assertSame(262, array_sum($cellTotals));
        self::assertSame(128, array_sum(array_column($cellRiskTotals, 'read')));
        self::assertSame(60, array_sum(array_column($cellRiskTotals, 'mutate_auto')));
        self::assertSame(74, array_sum(array_column($cellRiskTotals, 'mutate_hitl')));

        // Exactly 8 pinned meta-tools, 1 identical authoritative AOT Ed25519 key across all 6 cells, and all 262 handlers reflected
        self::assertCount(1, array_unique($observedAuthoritativeKeys));
        sort($pinnedTools, SORT_STRING);
        self::assertSame(DynamicToolsetCatalog::PINNED_META_TOOLS, $pinnedTools);
        self::assertSame(262, $reflectedHandlerCount);

        // Zero manual *McpTool.php files across apps/ai and modules/ (ADR-N03)
        self::assertSame([], $this->findManualMcpToolFiles($root.'/apps/ai'));
        self::assertSame([], $this->findManualMcpToolFiles($root.'/modules'));

        // Verify all #[ExposeMcp] classes in modules/ satisfy #[Operation], #[ExposeMcp], and execute() + #[\NoDiscard]
        $this->assertAllExposeMcpClassesCompliant($root.'/modules');
    }

    #[Test]
    public function validatesAllNineAifinaSeamToolsBindAccountingAppSeatAndPinnedSha256(): void
    {
        $jcs = new JcsCanonicalizer();
        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), $this->makeCanonicalJson($jcs));
        $boundaryValidator = new RecursiveBoundarySchemaValidator();

        $root = dirname(__DIR__, 4);
        $federatedAifina = CanonicalToolRegistry::canonicalAifinaProxyTools();
        self::assertCount(8, $federatedAifina);

        $modes = ['read' => 0, 'mutate_auto' => 0, 'mutate_hitl' => 0];
        foreach ($federatedAifina as $descriptor) {
            $boundaryValidator->validateDescriptor($descriptor);
            $registry->registerArrayDescriptor($descriptor);

            self::assertSame('federated', $descriptor['owner_cell']);
            self::assertSame('app:accounting', $descriptor['required_tariff_slot']);
            self::assertSame('app:accounting', $descriptor['required_app_seat']);
            self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', (string) $descriptor['schema_sha256']);
            $handlerFqcn = (string) $descriptor['handler_fqcn'];
            $this->ensureClassLoaded($handlerFqcn, $root);
            self::assertTrue(class_exists($handlerFqcn));

            $ref = new ReflectionClass($handlerFqcn);
            self::assertNotEmpty($ref->getAttributes(Operation::class));
            self::assertNotEmpty($ref->getAttributes(ExposeMcp::class));
            self::assertNotEmpty($ref->getMethod('execute')->getAttributes(NoDiscard::class));

            ++$modes[(string) $descriptor['risk_mode']];
        }

        // 9th iFina seam tool: aifina_sync_accounting_facts in central/Billing (Mutate Auto)
        if (! class_exists(SdkManifestBridge::class)) {
            require_once $root.'/tools/src/Manifest/SdkManifestBridge.php';
        }
        $this->ensureClassLoaded(AiFinaFederatedManifest::class, $root);
        self::assertTrue(class_exists(AiFinaFederatedManifest::class));
        $aifinaManifest = new AiFinaFederatedManifest();
        self::assertSame('app:accounting', $aifinaManifest->tariffSlot());
        self::assertTrue($aifinaManifest->requiresPersonalAppSeat());
        self::assertCount(4, $aifinaManifest->pinnedMcpTools());

        $this->ensureClassLoaded(SyncAifinaAccountingFactsAction::class, $root);
        self::assertTrue(class_exists(SyncAifinaAccountingFactsAction::class));
        $syncRef = new ReflectionClass(SyncAifinaAccountingFactsAction::class);
        $opAttrs = $syncRef->getAttributes(Operation::class);
        $mcpAttrs = $syncRef->getAttributes(ExposeMcp::class);
        $entAttrs = $syncRef->getAttributes(RequiresEntitlement::class);
        $permAttrs = $syncRef->getAttributes(RequiresPermission::class);
        self::assertCount(1, $opAttrs);
        self::assertCount(1, $mcpAttrs);
        self::assertCount(1, $entAttrs);
        self::assertCount(1, $permAttrs);
        self::assertNotEmpty($syncRef->getMethod('execute')->getAttributes(NoDiscard::class));

        /** @var Operation $opAttr */
        $opAttr = $opAttrs[0]->newInstance();
        /** @var ExposeMcp $mcpAttr */
        $mcpAttr = $mcpAttrs[0]->newInstance();
        /** @var RequiresEntitlement $entAttr */
        $entAttr = $entAttrs[0]->newInstance();
        /** @var RequiresPermission $permAttr */
        $permAttr = $permAttrs[0]->newInstance();

        self::assertSame('aifina.facts.sync', $opAttr->id);
        self::assertTrue($opAttr->mutation);
        self::assertNotSame(HitlPolicy::REQUIRED_CONFIRMATION_GATE, $opAttr->hitl);
        self::assertSame('aifina_sync_accounting_facts', $mcpAttr->name);
        self::assertFalse($mcpAttr->readOnlyHint);
        self::assertSame('app:accounting', $entAttr->appSlot);
        self::assertTrue($entAttr->requiresUserSeat);
        self::assertSame('aifina.facts.sync', $permAttr->permissionKey);

        $syncSpec = (new SdkManifestBridge())->reflectOperationClass(SyncAifinaAccountingFactsAction::class);
        $this->assertSchemaTreeSafe($syncSpec->inputSchema, true);
        $this->assertSchemaTreeSafe($syncSpec->outputSchema, true);
        ++$modes['mutate_auto'];

        self::assertSame(['read' => 5, 'mutate_auto' => 1, 'mutate_hitl' => 3], $modes);
    }

    #[Test]
    public function rejectsInjectedBoundaryFieldsInOneOfFloatsInOutputSchemaTamperedSignaturesAndManualMcpToolFiles(): void
    {
        $jcs = new JcsCanonicalizer();
        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), $this->makeCanonicalJson($jcs));
        $boundaryValidator = new RecursiveBoundarySchemaValidator();

        // 1. Negative: Injecting `company_id` inside `oneOf` must fail closed
        $poisonedOneOf = [
            'schema_version' => 2,
            'name' => 'sales_poisoned_oneof',
            'x-flexcrm-logical-tool' => 'sales.poisoned_oneof',
            'operation_id' => 'sales.poisoned.oneof',
            'handler_fqcn' => 'FlexCrm\\Modules\\Sales\\Application\\Queries\\SearchDealsQuery',
            'module' => 'sales',
            'owner_cell' => 'crm',
            'description' => 'Negative test descriptor injecting company_id inside oneOf.',
            'pinned' => false,
            'deferred' => true,
            'cache_scope' => 'principal',
            'risk_mode' => 'read',
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            'confirmation_policy' => ['mode' => 'none', 'ttl_seconds' => null, 'four_eyes_required' => false],
            'required_tariff_slot' => 'plan:base',
            'required_tariff_feature' => 'sales.core.enabled',
            'required_app_seat' => null,
            'required_permissions' => ['sales.deal.view'],
            'taint_category' => 'safe_internal',
            'schema_sha256' => null,
            'input_schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'oneOf' => [[
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => ['company_id' => ['type' => 'string']],
                ]],
            ],
            'output_schema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => []],
        ];

        try {
            $boundaryValidator->validateDescriptor($poisonedOneOf);
            self::fail('Expected RecursiveBoundarySchemaValidator to reject company_id inside oneOf.');
        } catch (DomainProblem $problem) {
            self::assertSame('mcp.boundary_schema_forbidden', $problem->errorCode);
        }

        try {
            $registry->registerArrayDescriptor($poisonedOneOf);
            self::fail('Expected CanonicalToolRegistry to reject company_id inside oneOf.');
        } catch (DomainProblem|McpFailure $problem) {
            self::assertContains($problem->getMessage(), ['boundary_parameter_forbidden', 'mcp.boundary_schema_forbidden']);
        }

        // 2. Negative: Injecting `type: "number"` in output_schema must fail closed
        $poisonedFloat = $poisonedOneOf;
        $poisonedFloat['name'] = 'sales_poisoned_float';
        $poisonedFloat['input_schema'] = ['type' => 'object', 'additionalProperties' => false, 'properties' => ['id' => ['type' => 'string']]];
        $poisonedFloat['output_schema'] = ['type' => 'object', 'additionalProperties' => false, 'properties' => ['total' => ['type' => 'number']]];

        try {
            $boundaryValidator->validateDescriptor($poisonedFloat);
            self::fail('Expected RecursiveBoundarySchemaValidator to reject float/number in output_schema.');
        } catch (DomainProblem $problem) {
            self::assertSame('mcp.float_schema_forbidden', $problem->errorCode);
        }

        // 3. Negative: Manual *McpTool.php class detection triggers explicitly
        $tempDir = sys_get_temp_dir().'/flexcrm-e105-manual-tool-'.bin2hex(random_bytes(4));
        self::assertTrue(mkdir($tempDir, 0700, true));
        try {
            $fakeManualFile = $tempDir.'/FakeMcpTool.php';
            file_put_contents($fakeManualFile, "<?php\nfinal class FakeMcpTool {}\n");
            $found = $this->findManualMcpToolFiles($tempDir);
            self::assertSame([$fakeManualFile], $found);
        } finally {
            @unlink($tempDir.'/FakeMcpTool.php');
            @rmdir($tempDir);
        }

        // 4. Negative: Tampered Ed25519 signature & self-signed attacker keypair both fail authoritative keyring pinning
        $root = dirname(__DIR__, 4);
        if (! class_exists(SdkManifestBridge::class)) {
            require_once $root.'/tools/src/Manifest/SdkManifestBridge.php';
        }
        $aiRaw = (string) file_get_contents($root.'/contracts/ai/mcp-tools.json');
        $_ = StreamingJsonLexer::scan($aiRaw, zeroFloat: true);
        /** @var object $aiCatalogObj */
        $aiCatalogObj = json_decode($aiRaw, false, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $aiCatalog */
        $aiCatalog = json_decode($aiRaw, true, 512, JSON_THROW_ON_ERROR);

        $authoritativePubKeyB64 = SdkManifestBridge::AOT_ED25519_PUBLIC_KEYRING[SdkManifestBridge::AOT_ED25519_KEY_ID];
        $pubBytes = base64_decode($authoritativePubKeyB64, true);
        $sigBytes = base64_decode((string) $aiCatalog['ed25519_signature'], true);
        self::assertIsString($pubBytes);
        self::assertIsString($sigBytes);

        $tamperedObj = clone $aiCatalogObj;
        unset($tamperedObj->ed25519_signature);
        $tamperedObj->manifest_hash = 'jcs-sha256-v1:'.str_repeat('0', 64);
        self::assertFalse(sodium_crypto_sign_verify_detached(
            $sigBytes,
            $jcs->canonicalizeValue($tamperedObj, true),
            $pubBytes,
        ));

        // Attacker re-signs canonical catalog using their own Ed25519 keypair and swaps ed25519_public_key
        $attackerKp = sodium_crypto_sign_keypair();
        $attackerPubB64 = base64_encode(sodium_crypto_sign_publickey($attackerKp));
        $attackerUnsignedObj = clone $aiCatalogObj;
        unset($attackerUnsignedObj->ed25519_signature);
        $attackerUnsignedObj->ed25519_public_key = $attackerPubB64;
        $attackerCanonical = $jcs->canonicalizeValue($attackerUnsignedObj, true);
        $attackerSigBytes = sodium_crypto_sign_detached(
            $attackerCanonical,
            sodium_crypto_sign_secretkey($attackerKp),
        );
        self::assertFalse(hash_equals($authoritativePubKeyB64, $attackerPubB64));
        self::assertFalse(sodium_crypto_sign_verify_detached(
            $attackerSigBytes,
            $attackerCanonical,
            $pubBytes,
        ));
    }

    /**
     * @param array<string, mixed> $tool
     * @param array<string, mixed> $v2Schema
     */
    private function assertValidV2Descriptor(array $tool, array $v2Schema): void
    {
        /** @var list<string> $required */
        $required = $v2Schema['required'];
        foreach ($required as $key) {
            self::assertArrayHasKey($key, $tool, "Missing required v2 property {$key}");
        }

        /** @var array<string, array<string, mixed>> $properties */
        $properties = $v2Schema['properties'];
        foreach (array_keys($tool) as $key) {
            self::assertArrayHasKey($key, $properties, "Unexpected property {$key} in v2 descriptor");
        }

        self::assertSame(2, $tool['schema_version']);
        self::assertMatchesRegularExpression('~'.$properties['name']['pattern'].'~u', (string) $tool['name']);
        self::assertStringNotContainsString('.', (string) $tool['name']);
        self::assertFalse(str_starts_with((string) $tool['name'], 'mcp__'));
        self::assertMatchesRegularExpression('~'.$properties['x-flexcrm-logical-tool']['pattern'].'~u', (string) $tool['x-flexcrm-logical-tool']);
        self::assertMatchesRegularExpression('~'.$properties['operation_id']['pattern'].'~u', (string) $tool['operation_id']);
        self::assertMatchesRegularExpression('~'.$properties['handler_fqcn']['pattern'].'~u', (string) $tool['handler_fqcn']);
        self::assertMatchesRegularExpression('~'.$properties['module']['pattern'].'~u', (string) $tool['module']);
        self::assertContains($tool['owner_cell'], $properties['owner_cell']['enum']);
        self::assertContains($tool['cache_scope'], $properties['cache_scope']['enum']);
        self::assertContains($tool['risk_mode'], $properties['risk_mode']['enum']);
        self::assertContains($tool['taint_category'], $properties['taint_category']['enum']);
        self::assertMatchesRegularExpression('~'.$properties['required_tariff_slot']['pattern'].'~u', (string) $tool['required_tariff_slot']);
        if ($tool['required_tariff_feature'] !== null) {
            self::assertMatchesRegularExpression('~'.$properties['required_tariff_feature']['pattern'].'~u', (string) $tool['required_tariff_feature']);
        }
        if ($tool['required_app_seat'] !== null) {
            self::assertMatchesRegularExpression('~'.$properties['required_app_seat']['pattern'].'~u', (string) $tool['required_app_seat']);
        }
        self::assertMatchesRegularExpression('~'.$properties['contract_hash']['pattern'].'~u', (string) $tool['contract_hash']);
    }

    /**
     * @param array<string, mixed> $node
     */
    private function assertSchemaTreeSafe(array $node, bool $checkBoundary): void
    {
        if (isset($node['type'])) {
            if (is_string($node['type'])) {
                self::assertNotSame('number', $node['type']);
            } elseif (is_array($node['type'])) {
                self::assertNotContains('number', $node['type']);
            }
        }

        if (isset($node['properties']) && is_array($node['properties'])) {
            foreach ($node['properties'] as $propName => $propSchema) {
                if ($checkBoundary) {
                    $norm = strtolower(str_replace('_', '', (string) $propName));
                    self::assertNotContains($norm, self::FORBIDDEN_BOUNDARY_KEYS_NORMALIZED, "Forbidden boundary key {$propName}");
                }
                if (is_array($propSchema)) {
                    $this->assertSchemaTreeSafe($propSchema, $checkBoundary);
                }
            }
        }

        foreach (['oneOf', 'anyOf', 'allOf'] as $combinator) {
            if (isset($node[$combinator]) && is_array($node[$combinator])) {
                foreach ($node[$combinator] as $branch) {
                    if (is_array($branch)) {
                        $this->assertSchemaTreeSafe($branch, $checkBoundary);
                    }
                }
            }
        }

        if (isset($node['items']) && is_array($node['items'])) {
            $this->assertSchemaTreeSafe($node['items'], $checkBoundary);
        }

        if (isset($node['$defs']) && is_array($node['$defs'])) {
            foreach ($node['$defs'] as $defNode) {
                if (is_array($defNode)) {
                    $this->assertSchemaTreeSafe($defNode, $checkBoundary);
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function findManualMcpToolFiles(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }
        $found = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        /** @var SplFileInfo $item */
        foreach ($it as $item) {
            if (! $item->isFile()) {
                continue;
            }
            $path = $item->getPathname();
            if (str_contains($path, '/tests/') || str_contains($path, '/vendor/') || str_contains($path, '/.private-vendor/')) {
                continue;
            }
            if (preg_match('/McpTool\.php\z/', $item->getFilename()) === 1) {
                $found[] = $path;
            }
        }
        sort($found, SORT_STRING);

        return $found;
    }

    private function assertAllExposeMcpClassesCompliant(string $modulesDir): void
    {
        $checked = 0;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($modulesDir, FilesystemIterator::SKIP_DOTS));
        /** @var SplFileInfo $item */
        foreach ($it as $item) {
            if (! $item->isFile() || $item->getExtension() !== 'php') {
                continue;
            }
            $path = $item->getPathname();
            if (str_contains($path, '/tests/') || str_contains($path, '/vendor/') || str_contains($path, '/.private-vendor/')) {
                continue;
            }
            $src = (string) file_get_contents($path);
            if (preg_match('/#\[ExposeMcp\b/', $src) !== 1) {
                continue;
            }
            if (preg_match('/namespace\s+([^;]+);/', $src, $ns) !== 1) {
                throw new RuntimeException("Cannot resolve namespace in {$path}");
            }
            $pos = strpos($src, '#[ExposeMcp');
            if ($pos === false || preg_match('/\bclass\s+(\w+)/', substr($src, $pos), $cm) !== 1) {
                throw new RuntimeException("Cannot resolve class name in {$path}");
            }
            $fqcn = $ns[1].'\\'.$cm[1];
            $this->ensureClassLoaded($fqcn, dirname($modulesDir));
            self::assertTrue(class_exists($fqcn), "Class {$fqcn} must be autoloadable.");
            $ref = new ReflectionClass($fqcn);
            self::assertNotEmpty($ref->getAttributes(Operation::class), "Missing #[Operation] on {$fqcn}");
            self::assertNotEmpty($ref->getAttributes(ExposeMcp::class), "Missing #[ExposeMcp] on {$fqcn}");
            self::assertTrue($ref->hasMethod('execute'), "Missing execute() on {$fqcn}");
            self::assertNotEmpty($ref->getMethod('execute')->getAttributes(NoDiscard::class), "Missing #[\\NoDiscard] on {$fqcn}::execute()");
            ++$checked;
        }
        self::assertGreaterThanOrEqual(250, $checked);
    }

    private function ensureClassLoaded(string $fqcn, string $repoRoot): void
    {
        if (! $this->rootAutoloadLoaded) {
            $this->rootAutoloadLoaded = true;
            $rootAutoload = $repoRoot.'/vendor/autoload.php';
            if (is_file($rootAutoload)) {
                require_once $rootAutoload;
            }
        }

        if (class_exists($fqcn, false) || class_exists($fqcn)) {
            return;
        }

        $prefixMap = $this->loadModulesPsr4Map($repoRoot);
        $normalized = ltrim($fqcn, '\\');
        foreach ($prefixMap as $prefix => $baseDirs) {
            if (! str_starts_with($normalized, $prefix)) {
                continue;
            }
            $relativePath = str_replace('\\', '/', substr($normalized, strlen($prefix))).'.php';
            foreach ($baseDirs as $baseDir) {
                $file = $baseDir.$relativePath;
                if (! is_file($file)) {
                    continue;
                }
                $dir = dirname($file);
                if (preg_match('#/Application/(?:Actions|Queries)(?:/|\z)#', $dir) === 1) {
                    foreach (glob($dir.'/*.php') ?: [] as $sibling) {
                        if ($sibling !== $file && preg_match('/(?:Input|Output|Dto|Result)\.php\z/', $sibling) === 1) {
                            require_once $sibling;
                        }
                    }
                }
                require_once $file;
                if (class_exists($fqcn, false)) {
                    return;
                }
            }
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function loadModulesPsr4Map(string $repoRoot): array
    {
        if ($this->psr4PrefixMap !== null) {
            return $this->psr4PrefixMap;
        }

        $composerFiles = array_merge(
            glob($repoRoot.'/modules/*/*/composer.json') ?: [],
            glob($repoRoot.'/modules/*/composer.json') ?: [],
        );
        sort($composerFiles, SORT_STRING);

        /** @var array<string, list<string>> $map */
        $map = [];
        foreach ($composerFiles as $composerPath) {
            $raw = file_get_contents($composerPath);
            if (! is_string($raw)) {
                continue;
            }
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            $autoload = $decoded['autoload'] ?? null;
            if (! is_array($autoload)) {
                continue;
            }
            $psr4 = $autoload['psr-4'] ?? null;
            if (! is_array($psr4)) {
                continue;
            }
            $pkgDir = dirname($composerPath);
            foreach ($psr4 as $prefix => $paths) {
                $normPrefix = rtrim((string) $prefix, '\\').'\\';
                $pathList = is_array($paths) ? $paths : [$paths];
                foreach ($pathList as $relPath) {
                    $map[$normPrefix][] = rtrim($pkgDir.'/'.ltrim((string) $relPath, '/'), '/').'/';
                }
            }
        }

        uksort($map, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->psr4PrefixMap = $map;

        return $map;
    }

    private function makeCanonicalJson(JcsCanonicalizer $jcs): CanonicalJson
    {
        return new class($jcs) implements CanonicalJson {
            public function __construct(private readonly JcsCanonicalizer $inner) {}

            public function canonicalize(string $json, bool $zeroFloat = false): string
            {
                return $this->inner->canonicalize($json, $zeroFloat);
            }
        };
    }
}
