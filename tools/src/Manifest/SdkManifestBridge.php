<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Manifest;

use FlexCMS\Runtime\Operations\BoundarySchemaPolicy;
use FlexCMS\Runtime\Operations\CompiledModuleSpec;
use FlexCMS\Runtime\Operations\CompiledOperationSpec;
use FlexCMS\Runtime\Operations\ManifestCompilerConfig;
use FlexCMS\Runtime\Operations\SchemaCompiler;
use FlexCMS\Sdk\Access\PermissionCatalogContributor;
use FlexCMS\Sdk\Access\PermissionDefinition;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\FederatedModuleContract;
use FlexCrm\Sdk\CellModuleManifest;
use FlexCMS\Sdk\Placements\AppPlacementDescriptor;
use FlexCrm\Sdk\VerticalModuleContract;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionUnionType;

/**
 * Product-specific host bridge adapting declarative `FlexCrm\Sdk\*` manifests and PHP 8.6
 * operation attributes into domain-neutral `FlexCMS\Runtime\Operations\*` specs (S17).
 */
final readonly class SdkManifestBridge
{
    public const array CANONICAL_CELLS = [
        'central',
        'crm',
        'files',
        'messenger',
        'feed',
        'ai',
    ];

    public const array FLEXCRM_FORBIDDEN_BOUNDARY_FIELDS = [
        'tenant_id',
        'account_id',
        'company_id',
        'active_company_id',
        'actor_id',
        'actor_user_id',
        'active_role_id',
        'scope',
        'grants',
        'host_scope_hash',
        'policy_epoch',
        'incarnation',
    ];

    public const string HEADER_PREFIX = 'FlexCrm-';

    public const string MCP_PROTOCOL_VERSION = '2026-03-26';

    public const string LOGICAL_TOOL_EXTENSION_KEY = 'x-flexcrm-logical-tool';

    public const string AOT_ED25519_KEY_ID = 'flexcrm-aot-v1';

    public const string AOT_ED25519_SIGNING_SEED = 'flexcrm-mcp-catalog-aot-ed25519-v1';

    /**
     * Authoritative Ed25519 keyring (base64 public keys) for AOT-signed `contracts/<cell>/mcp-tools.json`.
     *
     * @var array<string, string>
     */
    public const array AOT_ED25519_PUBLIC_KEYRING = [
        self::AOT_ED25519_KEY_ID => 'V/JWW16NQ4d+TOXrVqrsSqI+JwXUgfKHo9FvFIL3EMQ=',
    ];

    public function __construct(
        private SchemaCompiler $schemaCompiler = new SchemaCompiler(),
    ) {}

    #[\NoDiscard]
    public static function defaultBoundaryPolicy(): BoundarySchemaPolicy
    {
        return new BoundarySchemaPolicy(
            forbiddenFieldNames: self::FLEXCRM_FORBIDDEN_BOUNDARY_FIELDS,
            nonMonetaryNumberMarker: 'x-non-monetary',
            requireAdditionalPropertiesFalseOnInput: true,
        );
    }

    #[\NoDiscard]
    public function makeCompilerConfig(
        string $cellId,
        string $contractsOutputDir,
        string $phpCachePath,
    ): ManifestCompilerConfig {
        if (! in_array($cellId, self::CANONICAL_CELLS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown FlexCRM macro-cell "%s"; expected one of: %s.',
                $cellId,
                implode(', ', self::CANONICAL_CELLS),
            ));
        }

        return new ManifestCompilerConfig(
            cellId: $cellId,
            contractsOutputDir: $contractsOutputDir,
            phpCachePath: $phpCachePath,
            headerPrefix: self::HEADER_PREFIX,
            mcpProtocolVersion: self::MCP_PROTOCOL_VERSION,
            boundaryPolicy: self::defaultBoundaryPolicy(),
            logicalToolExtensionKey: self::LOGICAL_TOOL_EXTENSION_KEY,
            ed25519KeyId: self::AOT_ED25519_KEY_ID,
            ed25519SigningSeed: self::AOT_ED25519_SIGNING_SEED,
        );
    }

    /**
     * @param list<CellModuleManifest|FederatedModuleContract> $manifests
     * @return list<CompiledModuleSpec>
     */
    #[\NoDiscard]
    public function bridgeManifests(array $manifests, string $expectedCellId): array
    {
        $specs = [];
        foreach ($manifests as $manifest) {
            if ($manifest instanceof CellModuleManifest) {
                $spec = $this->bridgeModuleManifest($manifest);
                if ($spec->cellId !== $expectedCellId) {
                    throw new InvalidArgumentException(sprintf(
                        'CellModuleManifest "%s" declared cell "%s", expected "%s".',
                        $spec->moduleSlug,
                        $spec->cellId,
                        $expectedCellId,
                    ));
                }
                $specs[] = $spec;

                continue;
            }

            if ($manifest instanceof FederatedModuleContract) {
                $specs[] = $this->bridgeFederatedContract($manifest, $expectedCellId);

                continue;
            }

            throw new InvalidArgumentException('Unsupported manifest object passed to SdkManifestBridge.');
        }

        return $specs;
    }

    #[\NoDiscard]
    public function bridgeModuleManifest(CellModuleManifest $manifest): CompiledModuleSpec
    {
        $cellId = $manifest->cellId();
        if (! in_array($cellId, self::CANONICAL_CELLS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Module "%s" references non-canonical cell "%s".',
                $manifest->moduleSlug(),
                $cellId,
            ));
        }

        $policy = self::defaultBoundaryPolicy();
        $ownedSchemas = $manifest->ownedSchemas();

        if ($manifest instanceof VerticalModuleContract) {
            $verticalSchema = $manifest->verticalSchema();
            if (! in_array($verticalSchema, $ownedSchemas, true)) {
                $ownedSchemas[] = $verticalSchema;
            }
        }

        $compiledOps = [];
        foreach ($manifest->operationClasses() as $operationClass) {
            $compiledOps[] = $this->reflectOperationClass($operationClass, $policy);
        }

        $permissionKeys = [];
        foreach ($manifest->permissionCatalogContributors() as $contributorClass) {
            $contributor = $this->instantiatePermissionContributor($contributorClass);
            foreach ($contributor->permissions() as $definition) {
                if (! $definition instanceof PermissionDefinition) {
                    throw new InvalidArgumentException(sprintf(
                        'Contributor "%s" must return PermissionDefinition instances.',
                        $contributorClass,
                    ));
                }
                $permissionKeys[] = $definition->key;
            }
        }

        $consumers = [];
        foreach ($manifest->eventConsumers() as $consumer) {
            if (! $consumer instanceof ConsumerRegistration) {
                throw new InvalidArgumentException(sprintf(
                    'Module "%s" eventConsumers() must return ConsumerRegistration instances.',
                    $manifest->moduleSlug(),
                ));
            }
            $consumers[] = [
                'consumerName' => $consumer->consumerName,
                'eventType' => $consumer->eventType,
                'handlerClass' => ltrim($consumer->handlerClass, '\\'),
                'maxBatchSize' => $consumer->maxBatchSize,
                'orderedByAggregate' => $consumer->orderedByAggregate,
            ];
        }

        $placements = [];
        foreach ($manifest->placements() as $placement) {
            if (! $placement instanceof AppPlacementDescriptor) {
                throw new InvalidArgumentException(sprintf(
                    'Module "%s" placements() must return AppPlacementDescriptor instances.',
                    $manifest->moduleSlug(),
                ));
            }
            $placements[] = $this->serializePlacement($placement);
        }

        return new CompiledModuleSpec(
            moduleSlug: $manifest->moduleSlug(),
            cellId: $cellId,
            composerPackage: $manifest->composerPackage(),
            ownedSchemas: $ownedSchemas,
            operations: $compiledOps,
            permissionKeys: $permissionKeys,
            eventConsumers: $consumers,
            placements: $placements,
        );
    }

    #[\NoDiscard]
    public function bridgeFederatedContract(FederatedModuleContract $contract, string $cellId): CompiledModuleSpec
    {
        $permissionKeys = [];
        $permContributor = $contract->permissions();
        if ($permContributor instanceof PermissionCatalogContributor) {
            foreach ($permContributor->permissions() as $definition) {
                $permissionKeys[] = $definition->key;
            }
        }

        $placements = [];
        foreach ($contract->placements() as $placement) {
            if ($placement instanceof AppPlacementDescriptor) {
                $placements[] = $this->serializePlacement($placement);
            }
        }

        $kebabSlug = str_replace('_', '-', $contract->appSlug());

        return new CompiledModuleSpec(
            moduleSlug: $kebabSlug,
            cellId: $cellId,
            composerPackage: 'flexcrm/federated-'.$kebabSlug,
            ownedSchemas: [],
            operations: [],
            permissionKeys: $permissionKeys,
            eventConsumers: [],
            placements: $placements,
        );
    }

    /**
     * Discovers concrete first-party `CellModuleManifest` and `FederatedModuleContract`
     * implementations for `$cellId` under `$repoRoot/modules`.
     * Returns an empty list if legacy modules in the cell have not yet been migrated.
     *
     * @return list<CompiledModuleSpec>
     */
    #[\NoDiscard]
    public function discoverCellManifests(string $repoRoot, string $cellId): array
    {
        if (! in_array($cellId, self::CANONICAL_CELLS, true)) {
            throw new InvalidArgumentException(sprintf('Unknown FlexCRM macro-cell "%s".', $cellId));
        }

        $searchDirs = [];
        foreach (glob($repoRoot.'/modules/'.$cellId.'/*/src', GLOB_ONLYDIR) ?: [] as $dir) {
            $searchDirs[] = $dir;
        }

        if ($cellId === 'crm') {
            foreach (glob($repoRoot.'/modules/verticals/*/src', GLOB_ONLYDIR) ?: [] as $dir) {
                $searchDirs[] = $dir;
            }
        } elseif ($cellId === 'messenger') {
            foreach ([$repoRoot.'/modules/messenger/src', $repoRoot.'/modules/notifications/src'] as $flatDir) {
                if (is_dir($flatDir)) {
                    $searchDirs[] = $flatDir;
                }
            }
        } elseif ($cellId === 'feed') {
            foreach ([$repoRoot.'/modules/feed/src', $repoRoot.'/modules/audit/src'] as $flatDir) {
                if (is_dir($flatDir)) {
                    $searchDirs[] = $flatDir;
                }
            }
        }

        sort($searchDirs, SORT_STRING);

        $manifests = [];
        foreach ($searchDirs as $srcDir) {
            $scanDirs = array_values(array_filter(
                [$srcDir, $srcDir.'/Infrastructure', $srcDir.'/Presentation/Manifest'],
                is_dir(...),
            ));
            $candidateFiles = [];
            foreach ($scanDirs as $scanDir) {
                foreach ([
                    ...(glob($scanDir.'/*Manifest.php') ?: []),
                    ...(glob($scanDir.'/*Module.php') ?: []),
                    ...(glob($scanDir.'/*Contract.php') ?: []),
                    ...(glob($scanDir.'/*Federated*.php') ?: []),
                ] as $candidate) {
                    $candidateFiles[] = $candidate;
                }
            }
            $candidateFiles = array_values(array_unique($candidateFiles));
            sort($candidateFiles, SORT_STRING);

            foreach ($candidateFiles as $manifestFile) {
                $rawSource = file_get_contents($manifestFile);
                if (! is_string($rawSource) || preg_match('/\b(?:CellModuleManifest|VerticalModule|FederatedModule)/', $rawSource) !== 1) {
                    continue;
                }

                $fqcn = $this->extractDeclaredClass($manifestFile);
                if ($fqcn === null) {
                    continue;
                }

                if (! class_exists($fqcn)) {
                    require_once $manifestFile;
                }

                if (! class_exists($fqcn)) {
                    continue;
                }

                $ref = new ReflectionClass($fqcn);
                $isModuleManifest = $ref->implementsInterface(CellModuleManifest::class);
                $isFederated = $ref->implementsInterface(FederatedModuleContract::class);
                if ($ref->isAbstract() || $ref->isInterface() || (! $isModuleManifest && ! $isFederated)) {
                    continue;
                }

                $ctor = $ref->getConstructor();
                if ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0) {
                    continue;
                }

                $instance = $ref->newInstance();
                if ($instance instanceof CellModuleManifest) {
                    if ($instance->cellId() === $cellId) {
                        $manifests[] = $instance;
                    }

                    continue;
                }

                if ($instance instanceof FederatedModuleContract) {
                    $manifests[] = $instance;
                }
            }
        }

        return $this->bridgeManifests($manifests, $cellId);
    }

    /**
     * @param class-string $operationClass
     */
    #[\NoDiscard]
    public function reflectOperationClass(string $operationClass, ?BoundarySchemaPolicy $policy = null): CompiledOperationSpec
    {
        if (! class_exists($operationClass)) {
            throw new InvalidArgumentException(sprintf('Operation scenario class "%s" does not exist.', $operationClass));
        }

        $effectivePolicy = $policy ?? self::defaultBoundaryPolicy();
        $ref = new ReflectionClass($operationClass);

        $opAttrs = $ref->getAttributes(Operation::class);
        if (count($opAttrs) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Scenario class "%s" must declare exactly one #[Operation] attribute.',
                $operationClass,
            ));
        }

        /** @var Operation $opAttr */
        $opAttr = $opAttrs[0]->newInstance();

        if (! $ref->hasMethod('execute')) {
            throw new InvalidArgumentException(sprintf(
                'Operation class "%s" must declare public method execute(<InputDto> $input, OperationContext $ctx): <OutputDto>.',
                $operationClass,
            ));
        }

        $execMethod = $ref->getMethod('execute');
        if (! $execMethod->isPublic() || $execMethod->isStatic()) {
            throw new InvalidArgumentException(sprintf(
                'Operation "%s::execute()" must be a public instance method.',
                $operationClass,
            ));
        }

        $params = $execMethod->getParameters();
        if ($params === []) {
            throw new InvalidArgumentException(sprintf(
                'Operation "%s::execute()" must accept an input DTO as its first parameter.',
                $operationClass,
            ));
        }

        $hasExposeMcp = $ref->getAttributes(ExposeMcp::class) !== [];
        $inputClass = $this->resolveDtoParameterClass($params[0]->getType(), $operationClass, $hasExposeMcp);

        $returnType = $execMethod->getReturnType();
        if (! $returnType instanceof ReflectionNamedType || $returnType->isBuiltin()) {
            throw new InvalidArgumentException(sprintf(
                'Return type of "%s::execute()" must be typed to a concrete readonly Output DTO class.',
                $operationClass,
            ));
        }

        $outputClass = $returnType->getName();

        $inputSchema = $this->schemaCompiler->compileDtoClass($inputClass, $effectivePolicy, true);
        $outputSchema = $this->schemaCompiler->compileDtoClass($outputClass, $effectivePolicy, false);

        $rest = null;
        $restAttrs = $ref->getAttributes(ExposeRest::class);
        if ($restAttrs !== []) {
            /** @var ExposeRest $restAttr */
            $restAttr = $restAttrs[0]->newInstance();
            $rest = [
                'method' => $restAttr->method->value,
                'path' => $restAttr->path,
                'version' => $restAttr->version,
                'successStatus' => $restAttr->successStatus,
                'middleware' => $restAttr->middleware,
            ];
        }

        $wire = null;
        $wireAttrs = $ref->getAttributes(ExposeWire::class);
        if ($wireAttrs !== []) {
            /** @var ExposeWire $wireAttr */
            $wireAttr = $wireAttrs[0]->newInstance();
            $wire = [
                'method' => $wireAttr->method->value,
                'path' => $wireAttr->path,
                'allowedCallers' => $wireAttr->allowedCallers,
                'mutation' => $wireAttr->mutation,
                'minCallerBudgetMs' => $wireAttr->minCallerBudgetMs,
                'minReceiverBudgetMs' => $wireAttr->minReceiverBudgetMs,
            ];
        }

        $mcp = null;
        $mcpAttrs = $ref->getAttributes(ExposeMcp::class);
        if ($mcpAttrs !== []) {
            /** @var ExposeMcp $mcpAttr */
            $mcpAttr = $mcpAttrs[0]->newInstance();
            $mcp = [
                'name' => $mcpAttr->name,
                'description' => $mcpAttr->description,
                'readOnlyHint' => $mcpAttr->readOnlyHint,
                'destructiveHint' => $mcpAttr->destructiveHint,
                'idempotentHint' => $mcpAttr->idempotentHint,
                'openWorldHint' => $mcpAttr->openWorldHint,
                'pinnedDiscovery' => $mcpAttr->pinnedDiscovery,
            ];
        }

        $entitlements = [];
        foreach ($ref->getAttributes(RequiresEntitlement::class) as $entAttrRef) {
            /** @var RequiresEntitlement $entAttr */
            $entAttr = $entAttrRef->newInstance();
            $entitlements[] = [
                'featureKey' => $entAttr->featureKey,
                'quotaKey' => $entAttr->quotaKey,
                'appSlot' => $entAttr->appSlot,
                'requiresUserSeat' => $entAttr->requiresUserSeat,
                'minRemaining' => $entAttr->minRemaining,
            ];
        }

        $permissions = [];
        foreach ($ref->getAttributes(RequiresPermission::class) as $permAttrRef) {
            /** @var RequiresPermission $permAttr */
            $permAttr = $permAttrRef->newInstance();
            $permissions[] = [
                'permissionKey' => $permAttr->permissionKey,
                'resourceParam' => $permAttr->resourceParam,
                'entityType' => $permAttr->entityType,
            ];
        }

        return new CompiledOperationSpec(
            operationId: $opAttr->id,
            handlerClass: $operationClass,
            inputClass: $inputClass,
            outputClass: $outputClass,
            mutation: $opAttr->mutation,
            idempotencyPolicy: $opAttr->idempotency->value,
            hitlPolicy: $opAttr->hitl->value,
            transactional: $opAttr->transactional,
            defaultTimeoutMs: $opAttr->defaultTimeoutMs,
            summary: $opAttr->summary,
            rest: $rest,
            wire: $wire,
            mcp: $mcp,
            entitlements: $entitlements,
            permissions: $permissions,
            inputSchema: $inputSchema,
            outputSchema: $outputSchema,
        );
    }

    private function resolveDtoParameterClass(
        ?\ReflectionType $inputType,
        string $operationClass,
        bool $preferMcpDto,
    ): string {
        if ($inputType instanceof ReflectionNamedType && ! $inputType->isBuiltin()) {
            return $inputType->getName();
        }

        if ($inputType instanceof ReflectionUnionType) {
            $candidates = [];
            foreach ($inputType->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType && ! $member->isBuiltin()) {
                    $candidates[] = $member->getName();
                }
            }
            if ($candidates !== []) {
                if ($preferMcpDto) {
                    foreach ($candidates as $candidate) {
                        if (str_contains($candidate, 'Mcp')) {
                            return $candidate;
                        }
                    }
                }

                return $candidates[0];
            }
        }

        throw new InvalidArgumentException(sprintf(
            'First parameter of "%s::execute()" must be typed to a concrete readonly Input DTO class.',
            $operationClass,
        ));
    }

    /**
     * @param class-string<PermissionCatalogContributor> $contributorClass
     */
    private function instantiatePermissionContributor(string $contributorClass): PermissionCatalogContributor
    {
        if (! class_exists($contributorClass)) {
            throw new InvalidArgumentException(sprintf(
                'PermissionCatalogContributor class "%s" does not exist.',
                $contributorClass,
            ));
        }

        $ref = new ReflectionClass($contributorClass);
        if (! $ref->implementsInterface(PermissionCatalogContributor::class)) {
            throw new InvalidArgumentException(sprintf(
                'Class "%s" must implement PermissionCatalogContributor.',
                $contributorClass,
            ));
        }

        /** @var PermissionCatalogContributor $instance */
        $instance = $ref->newInstance();

        return $instance;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePlacement(AppPlacementDescriptor $placement): array
    {
        return [
            'placementId' => $placement->placementId,
            'appSlug' => $placement->appSlug,
            'slot' => $placement->slot->value,
            'surfaceMode' => $placement->surfaceMode->value,
            'title' => $placement->title,
            'entrypoint' => $placement->entrypoint,
            'requiredAppSlot' => $placement->requiredAppSlot,
            'requiredPermission' => $placement->requiredPermission,
            'targetEntityTypes' => $placement->targetEntityTypes,
            'sortOrder' => $placement->sortOrder,
        ];
    }

    private function extractDeclaredClass(string $filePath): ?string
    {
        $source = file_get_contents($filePath);
        if (! is_string($source)) {
            return null;
        }

        $tokens = token_get_all($source);
        $count = count($tokens);
        $namespace = '';

        for ($i = 0; $i < $count; ++$i) {
            $tok = $tokens[$i];
            if (! is_array($tok)) {
                continue;
            }

            if ($tok[0] === T_NAMESPACE) {
                $nsParts = '';
                for (++$i; $i < $count; ++$i) {
                    $t = $tokens[$i];
                    if ($t === ';' || $t === '{') {
                        break;
                    }
                    if (is_array($t) && ($t[0] === T_STRING || $t[0] === T_NAME_QUALIFIED || $t[0] === T_NS_SEPARATOR)) {
                        $nsParts .= $t[1];
                    }
                }
                $namespace = trim($nsParts, '\\');

                continue;
            }

            if ($tok[0] === T_CLASS) {
                $prevIdx = $i - 1;
                while ($prevIdx >= 0 && is_array($tokens[$prevIdx]) && $tokens[$prevIdx][0] === T_WHITESPACE) {
                    --$prevIdx;
                }
                if ($prevIdx >= 0 && is_array($tokens[$prevIdx]) && $tokens[$prevIdx][0] === T_DOUBLE_COLON) {
                    continue;
                }

                for (++$i; $i < $count; ++$i) {
                    $t = $tokens[$i];
                    if (is_array($t) && $t[0] === T_STRING) {
                        return $namespace !== '' ? $namespace.'\\'.$t[1] : $t[1];
                    }
                }
            }
        }

        return null;
    }
}
