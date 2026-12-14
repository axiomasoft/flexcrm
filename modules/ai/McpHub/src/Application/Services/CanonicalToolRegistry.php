<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Services;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Contracts\ToolDescriptor;
use FlexCrm\Modules\McpHub\Contracts\ToolRiskClass;
use FlexCrm\Modules\McpHub\Infrastructure\RecursiveBoundarySchemaValidator;
use stdClass;

/**
 * Canonical MCP tool registry for `apps/ai` (`ADR-N03`, `CF-09`, `CF-22`).
 *
 * Per `CF-22` / `ADR-N24`, `aifina_*` (`owner_cell: federated`, `trust_tier: first_party_sibling`)
 * is explicitly permitted without any `aifina` prefix ban, subject to `required_tariff_slot = 'app:accounting'`,
 * `required_app_seat = 'app:accounting'`, and RFC 8785 JCS `schema_sha256` pinning.
 */
final class CanonicalToolRegistry
{
    public const string TOOL_NAME_PATTERN = '/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/';
    public const string LOGICAL_TOOL_PATTERN = '/\A[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{2,55}\z/';

    /**
     * Explicit bidirectional wire <-> logical federation mapping for aiFina tools (no regex/str_replace rewrites).
     *
     * @var array<string, string>
     */
    public const array AIFINA_FEDERATION_TOOL_NAME_MAP = [
        'aifina_federation_get_deal_settlement_status' => 'aifina.federation.get_deal_settlement_status',
    ];

    /**
     * Explicit v2 descriptor `x-flexcrm-logical-tool` adapter table conforming strictly to
     * `contracts/_shared/mcp-tool-descriptor.v2.schema.json` (`<domain>.<tool>`, no regex rewrites).
     *
     * @var array<string, string>
     */
    public const array AIFINA_FEDERATION_V2_LOGICAL_TOOL_MAP = [
        'aifina_federation_get_deal_settlement_status' => 'aifina.federation_get_deal_settlement_status',
    ];

    /**
     * Explicitly designated legacy aiFina proxy tools permitted to use the transitional 3-field pin
     * until sunset (`2027-03-31`). Mandatory federated tools (e.g. F01) are NEVER listed here.
     *
     * @var list<string>
     */
    public const array LEGACY_AIFINA_PROXY_TOOLS = [
        'aifina_list_journal_entries',
        'aifina_get_invoice_reconciliation',
        'aifina_list_bank_statements',
        'aifina_get_tax_calendar',
        'aifina_create_payment_draft',
        'aifina_post_primary_document',
        'aifina_issue_upd_document',
    ];

    /** @var array<string, ToolDescriptor> */
    private array $tools = [];

    /** @var array<string, array<string, mixed>> */
    private array $v2Metadata = [];

    public function __construct(
        private readonly ToolSchemaValidator $validator,
        private readonly CanonicalJson $jcs,
        private readonly RecursiveBoundarySchemaValidator $boundaryValidator = new RecursiveBoundarySchemaValidator(),
    ) {}

    public function register(stdClass $descriptor): void
    {
        $name = $descriptor->name ?? null;
        if (! is_string($name) || ! preg_match(self::TOOL_NAME_PATTERN, $name)) {
            throw new McpFailure('invalid_canonical_tool_name');
        }
        $logicalTool = $descriptor->{'x-flexcrm-logical-tool'} ?? null;
        if ($logicalTool !== null && (! is_string($logicalTool) || ! preg_match(self::LOGICAL_TOOL_PATTERN, $logicalTool))) {
            throw new McpFailure('invalid_canonical_tool_name');
        }
        if (str_starts_with($name, 'aifina_federation_') && ! isset(self::AIFINA_FEDERATION_TOOL_NAME_MAP[$name])) {
            throw new McpFailure('invalid_canonical_tool_name');
        }
        if (isset(self::AIFINA_FEDERATION_TOOL_NAME_MAP[$name])) {
            if ($logicalTool !== null && $logicalTool !== self::AIFINA_FEDERATION_V2_LOGICAL_TOOL_MAP[$name]) {
                throw new McpFailure('invalid_canonical_tool_name');
            }
            $opId = $descriptor->operation_id ?? null;
            if ($opId !== null && $opId !== self::AIFINA_FEDERATION_TOOL_NAME_MAP[$name]) {
                throw new McpFailure('invalid_canonical_tool_name');
            }
        }
        $wireName = $name;
        if ((property_exists($descriptor, 'wire_name') && $descriptor->wire_name !== $wireName) || isset($this->tools[$wireName])) {
            throw new McpFailure('invalid_wire_tool_name');
        }

        $ownerCell = $descriptor->owner_cell ?? 'ai';
        if (! is_string($ownerCell) || ! in_array($ownerCell, ['central', 'crm', 'files', 'messenger', 'feed', 'ai', 'federated'], true)) {
            throw new McpFailure('invalid_tool_descriptor');
        }

        $schema = $descriptor->input_schema ?? null;
        $description = $descriptor->description ?? null;
        $risk = $this->risk($descriptor);
        $tariffSlot = is_string($descriptor->required_tariff_slot ?? null)
            ? $descriptor->required_tariff_slot
            : (is_string($descriptor->tariff_slot ?? null) ? $descriptor->tariff_slot : 'plan:base');
        $tariffFeature = is_string($descriptor->required_tariff_feature ?? null)
            ? $descriptor->required_tariff_feature
            : (is_string($descriptor->tariff_feature ?? null) ? $descriptor->tariff_feature : null);
        $feature = $tariffFeature ?? (is_string($descriptor->tariff_slot ?? null) ? $descriptor->tariff_slot : null);
        $requiredAppSeat = is_string($descriptor->required_app_seat ?? null) ? $descriptor->required_app_seat : null;

        // CF-22: federated iFina (`aifina_*` in McpHub) is allowed and must bind slot + personal AppSeat `app:accounting` + schema_sha256
        if ($ownerCell === 'federated' || str_starts_with($name, 'aifina_')) {
            if ($tariffSlot !== 'app:accounting') {
                throw new McpFailure('aifina_requires_accounting_slot');
            }
            if ($ownerCell === 'federated') {
                if ($requiredAppSeat !== 'app:accounting') {
                    throw new McpFailure('aifina_requires_personal_app_seat');
                }
                $schemaSha256 = $descriptor->schema_sha256 ?? null;
                if (! is_string($schemaSha256) || preg_match('/\A[0-9a-f]{64}\z/', $schemaSha256) !== 1) {
                    throw new McpFailure('missing_federated_schema_sha256');
                }
            }
        }

        $capabilities = $descriptor->required_permissions ?? [$descriptor->required_capability ?? null];
        $confirmationPolicy = $descriptor->confirmation_policy ?? null;
        $policyMode = $confirmationPolicy instanceof stdClass && is_string($confirmationPolicy->mode ?? null)
            ? $confirmationPolicy->mode
            : 'none';
        $requiresConfirmation = ($descriptor->requires_confirmation ?? null)
            ?? (($descriptor->risk_mode ?? null) === 'mutate_hitl' || $policyMode !== 'none');
        $confirmationTtl = ($descriptor->confirmation_ttl_seconds ?? null)
            ?? ($confirmationPolicy instanceof stdClass ? ($confirmationPolicy->ttl_seconds ?? null) : null);
        $requiresIdempotency = $descriptor->idempotency_required ?? ($requiresConfirmation === true);

        if (! $schema instanceof stdClass || ! is_string($description) || $risk === null
            || ($feature !== null && (! is_string($feature) || $feature === ''))
            || ! is_bool($requiresConfirmation) || ! is_bool($requiresIdempotency)
            || ($confirmationTtl !== null && (! is_int($confirmationTtl) || $confirmationTtl < 1 || $confirmationTtl > 300))
            || ! is_array($capabilities) || ! array_is_list($capabilities)) {
            throw new McpFailure('invalid_tool_descriptor');
        }
        foreach ($capabilities as $capability) {
            if (! is_string($capability) || ! preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z0-9_]+){1,4}\z/', $capability)) {
                throw new McpFailure('invalid_tool_capability');
            }
        }
        $this->validator->assertDescription($description);
        $this->validator->lint($schema);
        $this->boundaryValidator->validate($schema, isInput: true, pointer: '#/input_schema');
        if (isset($descriptor->output_schema) && $descriptor->output_schema instanceof stdClass) {
            $this->validator->assertSafeTree($descriptor->output_schema);
            $this->boundaryValidator->validate($descriptor->output_schema, isInput: false, pointer: '#/output_schema');
        }

        $contract = clone $descriptor;
        unset($contract->contract_hash);
        $canonical = $this->jcs->canonicalize(json_encode($contract, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), zeroFloat: true);
        $digest = hash('sha256', $canonical);
        $published = $descriptor->contract_hash ?? null;
        if ($published !== null && $published !== 'sha-256:'.$digest && $published !== 'jcs-sha256-v1:'.$digest) {
            throw new McpFailure('invalid_published_contract_hash');
        }

        $isV2 = ($descriptor->schema_version ?? null) === 2;
        $effectiveContractHash = $isV2
            ? 'jcs-sha256-v1:'.$digest
            : 'sha-256:'.$digest;

        $this->tools[$wireName] = new ToolDescriptor(
            $name,
            $wireName,
            $description,
            $risk,
            $feature,
            $capabilities,
            $this->jcs->canonicalize(json_encode($schema, JSON_THROW_ON_ERROR), zeroFloat: true),
            $effectiveContractHash,
            $requiresConfirmation,
            $confirmationTtl,
            $requiresIdempotency,
        );

        $riskMode = is_string($descriptor->risk_mode ?? null)
            ? $descriptor->risk_mode
            : match ($risk) {
                ToolRiskClass::Read => 'read',
                ToolRiskClass::MutateReversible => 'mutate_auto',
                ToolRiskClass::MutateIrreversible => 'mutate_hitl',
            };

        /** @var array<string, mixed> $decodedInputSchema */
        $decodedInputSchema = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $decodedOutputSchema */
        $decodedOutputSchema = isset($descriptor->output_schema) && $descriptor->output_schema instanceof stdClass
            ? json_decode(json_encode($descriptor->output_schema, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR)
            : ['type' => 'object', 'additionalProperties' => false, 'properties' => []];

        $resolvedLogicalTool = isset(self::AIFINA_FEDERATION_V2_LOGICAL_TOOL_MAP[$name])
            ? self::AIFINA_FEDERATION_V2_LOGICAL_TOOL_MAP[$name]
            : (is_string($logicalTool) ? $logicalTool : str_replace('_', '.', $name));

        $this->v2Metadata[$wireName] = [
            'schema_version' => 2,
            'name' => $name,
            'x-flexcrm-logical-tool' => $resolvedLogicalTool,
            'operation_id' => isset(self::AIFINA_FEDERATION_TOOL_NAME_MAP[$name])
                ? self::AIFINA_FEDERATION_TOOL_NAME_MAP[$name]
                : (is_string($descriptor->operation_id ?? null) ? $descriptor->operation_id : 'mcp.'.$name.'.execute'),
            'handler_fqcn' => is_string($descriptor->handler_fqcn ?? null) ? $descriptor->handler_fqcn : '',
            'module' => is_string($descriptor->module ?? null) ? $descriptor->module : explode('_', $name)[0],
            'owner_cell' => $ownerCell,
            'description' => $description,
            'pinned' => (bool) ($descriptor->pinned ?? false),
            'deferred' => (bool) ($descriptor->deferred ?? ! ($descriptor->pinned ?? false)),
            'cache_scope' => is_string($descriptor->cache_scope ?? null) ? $descriptor->cache_scope : 'principal',
            'risk_mode' => $riskMode,
            'annotations' => [
                'readOnlyHint' => $riskMode === 'read',
                'destructiveHint' => $riskMode === 'mutate_hitl',
                'idempotentHint' => $riskMode === 'read' || $requiresIdempotency,
                'openWorldHint' => $ownerCell === 'federated',
            ],
            'confirmation_policy' => [
                'mode' => $requiresConfirmation ? ($policyMode !== 'none' ? $policyMode : 'required') : 'none',
                'ttl_seconds' => $requiresConfirmation ? ($confirmationTtl ?? 300) : null,
                'four_eyes_required' => $confirmationPolicy instanceof stdClass
                    ? (bool) ($confirmationPolicy->four_eyes_required ?? false)
                    : false,
            ],
            'required_tariff_slot' => $tariffSlot,
            'required_tariff_feature' => $tariffFeature,
            'required_app_seat' => $requiredAppSeat,
            'required_permissions' => $capabilities,
            'taint_category' => is_string($descriptor->taint_category ?? null)
                ? $descriptor->taint_category
                : ($ownerCell === 'federated' ? 'external_egress' : 'safe_internal'),
            'schema_sha256' => is_string($descriptor->schema_sha256 ?? null) ? $descriptor->schema_sha256 : null,
            'input_schema' => $decodedInputSchema,
            'output_schema' => $decodedOutputSchema,
            'contract_hash' => 'jcs-sha256-v1:'.$digest,
        ];
    }

    /**
     * Registers an associative array v2 tool descriptor (`mcp-tool-descriptor.v2.schema.json`).
     *
     * @param array<string, mixed> $descriptor
     */
    public function registerArrayDescriptor(array $descriptor): void
    {
        /** @var stdClass $object */
        $object = json_decode(json_encode($descriptor, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), false, 64, JSON_THROW_ON_ERROR);
        $this->register($object);
    }

    /** @return array<string, ToolDescriptor> */
    public function tools(): array
    {
        $tools = $this->tools;
        ksort($tools, SORT_STRING);

        return $tools;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    #[\NoDiscard]
    public function v2Descriptors(): array
    {
        $items = $this->v2Metadata;
        ksort($items, SORT_STRING);

        return $items;
    }

    /**
     * @return ?array<string, mixed>
     */
    #[\NoDiscard]
    public function v2Descriptor(string $toolName): ?array
    {
        return $this->v2Metadata[$toolName] ?? null;
    }

    /**
     * Explicit lookup from remote aiFina wire tool name to logical FlexCRM name (no regex rewrites).
     */
    #[\NoDiscard]
    public static function resolveAifinaLogicalName(string $remoteName): ?string
    {
        return self::AIFINA_FEDERATION_TOOL_NAME_MAP[$remoteName] ?? null;
    }

    /**
     * Explicit lookup from logical FlexCRM name to remote aiFina wire tool name (no regex rewrites).
     */
    #[\NoDiscard]
    public static function resolveAifinaRemoteName(string $logicalName): ?string
    {
        $found = array_search($logicalName, self::AIFINA_FEDERATION_TOOL_NAME_MAP, true);

        return is_string($found) ? $found : null;
    }

    /**
     * Computes RFC 8785 JCS SHA-256 (`schema_sha256`) over `{name, description, inputSchema}`.
     *
     * @param array<string, mixed> $inputSchema
     */
    #[\NoDiscard]
    public static function computeSchemaSha256(string $name, string $description, array $inputSchema): string
    {
        $jcs = new JcsCanonicalizer();
        $canonical = $jcs->canonicalizeValue([
            'name' => $name,
            'description' => $description,
            'inputSchema' => $inputSchema,
        ], true);

        return hash('sha256', $canonical);
    }

    /**
     * Registers the 8 Pinned Meta-Tools (`03 §2.1`) and 8 federated `iFina` proxy tools (`03 §5.9`, `CF-22`).
     */
    public function registerCanonicalAiAndAifinaTools(): void
    {
        foreach (array_merge(self::canonicalPinnedMetaTools(), self::canonicalAifinaProxyTools()) as $descriptor) {
            if (! isset($this->tools[$descriptor['name']])) {
                $this->registerArrayDescriptor($descriptor);
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public static function canonicalPinnedMetaTools(): array
    {
        return [
            self::buildDescriptor(
                name: 'mcp_discover_tools',
                logical: 'mcp.discover_tools',
                operationId: 'mcp.catalog.discover_tools',
                handlerFqcn: 'FlexCrm\\Modules\\McpHub\\Application\\Queries\\DiscoverToolsQuery',
                module: 'mcp_hub',
                ownerCell: 'ai',
                description: 'Search relevant MCP tools inside the narrowed D1..D4 catalog by query and domain.',
                pinned: true,
                riskMode: 'read',
                tariffSlot: 'plan:base',
                tariffFeature: 'ai.mcp.enabled',
                appSeat: null,
                permissions: ['ai.mcp.discover'],
                inputProperties: [
                    'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 256],
                    'domain' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{1,31}$'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 25],
                    'provider' => ['type' => 'string', 'enum' => ['generic', 'anthropic', 'openai', 'gemini', 'grok']],
                ],
                required: ['query'],
            ),
            self::buildDescriptor(
                name: 'mcp_describe_tool',
                logical: 'mcp.describe_tool',
                operationId: 'mcp.catalog.describe_tool',
                handlerFqcn: 'FlexCrm\\Modules\\McpHub\\Application\\Queries\\DescribeToolQuery',
                module: 'mcp_hub',
                ownerCell: 'ai',
                description: 'Return full JSON Schema 2020-12 input/output contracts and HITL policy for an authorized MCP tool.',
                pinned: true,
                riskMode: 'read',
                tariffSlot: 'plan:base',
                tariffFeature: 'ai.mcp.enabled',
                appSeat: null,
                permissions: ['ai.mcp.discover'],
                inputProperties: [
                    'tool_name' => ['type' => 'string', 'pattern' => '^(?!mcp__)[a-z][a-z0-9_]{2,63}$'],
                ],
                required: ['tool_name'],
            ),
            self::buildDescriptor(
                name: 'mcp_invoke_tool',
                logical: 'mcp.invoke_tool',
                operationId: 'mcp.catalog.invoke_tool',
                handlerFqcn: 'FlexCrm\\Modules\\McpHub\\Application\\Queries\\InvokeDelegatedToolQuery',
                module: 'mcp_hub',
                ownerCell: 'ai',
                description: 'Invoke a discovered MCP tool through DynamicToolsetCatalog, BoundaryGuard, TaintGate, and ConfirmationGate.',
                pinned: true,
                riskMode: 'read',
                tariffSlot: 'plan:base',
                tariffFeature: 'ai.mcp.enabled',
                appSeat: null,
                permissions: ['ai.mcp.discover'],
                inputProperties: [
                    'tool_name' => ['type' => 'string', 'pattern' => '^(?!mcp__)[a-z][a-z0-9_]{2,63}$'],
                    'arguments_json' => ['type' => 'string', 'maxLength' => 65536],
                    'approval_ticket' => ['type' => 'string', 'maxLength' => 160],
                    'explicit_taint_ack' => ['type' => 'boolean'],
                ],
                required: ['tool_name', 'arguments_json'],
            ),
            self::buildDescriptor(
                name: 'mcp_list_domains',
                logical: 'mcp.list_domains',
                operationId: 'mcp.catalog.list_domains',
                handlerFqcn: 'FlexCrm\\Modules\\McpHub\\Application\\Queries\\ListMcpDomainsQuery',
                module: 'mcp_hub',
                ownerCell: 'ai',
                description: 'Return compact domain/module summary and Read/Mutate Auto/Mutate HITL counts narrowed by active entitlements and role.',
                pinned: true,
                riskMode: 'read',
                tariffSlot: 'plan:base',
                tariffFeature: 'ai.mcp.enabled',
                appSeat: null,
                permissions: ['ai.mcp.discover'],
                inputProperties: [
                    'include_empty' => ['type' => 'boolean'],
                ],
                required: [],
            ),
            self::buildDescriptor(
                name: 'mcp_confirmation_status',
                logical: 'mcp.confirmation_status',
                operationId: 'mcp.hitl.get_confirmation_status',
                handlerFqcn: 'FlexCrm\\Modules\\McpHub\\Application\\Queries\\GetConfirmationStatusQuery',
                module: 'mcp_hub',
                ownerCell: 'ai',
                description: 'Inspect 2-phase ConfirmationGate status, remaining TTL, and outcome by gate_id without mutating state.',
                pinned: true,
                riskMode: 'read',
                tariffSlot: 'plan:base',
                tariffFeature: 'ai.mcp.enabled',
                appSeat: null,
                permissions: ['ai.mcp.discover'],
                inputProperties: [
                    'gate_id' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 128],
                ],
                required: ['gate_id'],
            ),
            self::buildDescriptor(
                name: 'knowledge_search',
                logical: 'knowledge.search',
                operationId: 'knowledge.chunks.search',
                handlerFqcn: 'FlexCrm\\Modules\\KnowledgeRag\\Application\\Queries\\SearchKnowledgeChunksQuery',
                module: 'knowledge_rag',
                ownerCell: 'ai',
                description: 'Search KnowKit chunks and mounted industry catalogs with Zero-Lag Batch Wire ACL.',
                pinned: true,
                riskMode: 'read',
                tariffSlot: 'plan:base',
                tariffFeature: 'ai.rag.enabled',
                appSeat: null,
                permissions: ['knowledge.chunk.view'],
                inputProperties: [
                    'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 512],
                    'top_k' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 40],
                ],
                required: ['query'],
            ),
            self::buildDescriptor(
                name: 'knowledge_disclose_evidence',
                logical: 'knowledge.disclose_evidence',
                operationId: 'knowledge.chunks.disclose_evidence',
                handlerFqcn: 'FlexCrm\\Modules\\KnowledgeRag\\Application\\Queries\\DiscloseEvidenceQuery',
                module: 'knowledge_rag',
                ownerCell: 'ai',
                description: 'Re-verify live ACL and disclose authorized evidence excerpts with silent exclusion on revocation.',
                pinned: true,
                riskMode: 'read',
                tariffSlot: 'plan:base',
                tariffFeature: 'ai.rag.enabled',
                appSeat: null,
                permissions: ['knowledge.chunk.view'],
                inputProperties: [
                    'chunk_id' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 128],
                ],
                required: ['chunk_id'],
            ),
            self::buildDescriptor(
                name: 'office_protocol',
                logical: 'office.protocol',
                operationId: 'office.protocol.execute',
                handlerFqcn: 'FlexCrm\\Modules\\OfficeAiBridge\\Application\\Queries\\ExecuteOfficeProtocolQuery',
                module: 'office_ai_bridge',
                ownerCell: 'ai',
                description: 'Execute Office Protocol v1 document operations under delegated run authority.',
                pinned: true,
                riskMode: 'read',
                tariffSlot: 'plan:base',
                tariffFeature: 'office_ai.core.enabled',
                appSeat: null,
                permissions: ['office_ai.session.use'],
                inputProperties: [
                    'action' => ['type' => 'string', 'enum' => ['office.search', 'office.read', 'office.describe', 'office.prepare', 'office.commit']],
                    'document_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
                ],
                required: ['action'],
            ),
        ];
    }

    /**
     * Returns the 8 federated `iFina` (`first_party_sibling`) proxy descriptors in `McpHub` (`CF-22`, `03 §5.9`).
     *
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public static function canonicalAifinaProxyTools(): array
    {
        return [
            self::buildDescriptor(
                name: 'aifina_federation_get_deal_settlement_status',
                logical: self::AIFINA_FEDERATION_V2_LOGICAL_TOOL_MAP['aifina_federation_get_deal_settlement_status'],
                operationId: self::AIFINA_FEDERATION_TOOL_NAME_MAP['aifina_federation_get_deal_settlement_status'],
                handlerFqcn: 'FlexCrm\\Modules\\McpHub\\Application\\Queries\\AifinaFederationGetDealSettlementStatusQuery',
                module: 'aifina',
                ownerCell: 'federated',
                description: 'Чтение статуса оплаты счёта, авансов У.Е. `ADVANCE_LOCK` и дебиторки по `dealUuid`',
                pinned: false,
                riskMode: 'read',
                tariffSlot: 'app:accounting',
                tariffFeature: 'aifina.core.enabled',
                appSeat: 'app:accounting',
                permissions: ['treasury.calendar.read'],
                inputProperties: [
                    'dealUuid' => [
                        'type' => 'string',
                        'x-provenance' => 'llm_free',
                    ],
                ],
                required: ['dealUuid'],
                outputSchema: self::f01DealSettlementOutputSchema(),
            ),
            self::buildDescriptor(
                name: 'aifina_list_journal_entries',
                logical: 'aifina.list_journal_entries',
                operationId: 'aifina.ledger.list_journal_entries',
                handlerFqcn: 'FlexCrm\\Modules\\McpHub\\Application\\Queries\\AifinaListJournalEntriesQuery',
                module: 'aifina',
                ownerCell: 'federated',
                description: 'List general ledger posting entries in iFina filtered by date range and account code.',
                pinned: false,
                riskMode: 'read',
                tariffSlot: 'app:accounting',
                tariffFeature: 'aifina.core.enabled',
                appSeat: 'app:accounting',
                permissions: ['aifina.ledger.view'],
                inputProperties: [
                    'period_start' => ['type' => 'string', 'format' => 'date'],
                    'period_end' => ['type' => 'string', 'format' => 'date'],
                    'account_code' => ['type' => 'string', 'maxLength' => 32],
                    'cursor' => ['type' => 'string', 'maxLength' => 128],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                ],
                required: ['period_start', 'period_end'],
            ),
            self::buildDescriptor(
                name: 'aifina_get_invoice_reconciliation',
                logical: 'aifina.get_invoice_reconciliation',
                operationId: 'aifina.reconciliation.get_invoice',
                handlerFqcn: 'FlexCrm\\Modules\\McpHub\\Application\\Queries\\AifinaGetInvoiceReconciliationQuery',
                module: 'aifina',
                ownerCell: 'federated',
                description: 'Inspect primary billing reconciliation status and settlement discrepancies in iFina.',
                pinned: false,
                riskMode: 'read',
                tariffSlot: 'app:accounting',
                tariffFeature: 'aifina.core.enabled',
                appSeat: 'app:accounting',
                permissions: ['aifina.reconciliation.view'],
                inputProperties: [
                    'external_invoice_ref' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 128],
                ],
                required: ['external_invoice_ref'],
            ),
            self::buildDescriptor(
                name: 'aifina_list_bank_statements',
                logical: 'aifina.list_bank_statements',
                operationId: 'aifina.bank.list_statements',
                handlerFqcn: 'FlexCrm\\Modules\\McpHub\\Application\\Queries\\AifinaListBankStatementsQuery',
                module: 'aifina',
                ownerCell: 'federated',
                description: 'List imported bank statement lines and settlement matches from iFina.',
                pinned: false,
                riskMode: 'read',
                tariffSlot: 'app:accounting',
                tariffFeature: 'aifina.core.enabled',
                appSeat: 'app:accounting',
                permissions: ['aifina.bank.view'],
                inputProperties: [
                    'statement_date_from' => ['type' => 'string', 'format' => 'date'],
                    'statement_date_to' => ['type' => 'string', 'format' => 'date'],
                    'bank_account_code' => ['type' => 'string', 'maxLength' => 34],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                ],
                required: ['statement_date_from', 'statement_date_to'],
            ),
            self::buildDescriptor(
                name: 'aifina_get_tax_calendar',
                logical: 'aifina.get_tax_calendar',
                operationId: 'aifina.tax.get_calendar',
                handlerFqcn: 'FlexCrm\\Modules\\McpHub\\Application\\Queries\\AifinaGetTaxCalendarQuery',
                module: 'aifina',
                ownerCell: 'federated',
                description: 'Read upcoming statutory tax deadlines and accrued minor-unit obligations from iFina.',
                pinned: false,
                riskMode: 'read',
                tariffSlot: 'app:accounting',
                tariffFeature: 'aifina.core.enabled',
                appSeat: 'app:accounting',
                permissions: ['aifina.tax.view'],
                inputProperties: [
                    'tax_year' => ['type' => 'integer', 'minimum' => 2020, 'maximum' => 2100],
                    'quarter' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 4],
                ],
                required: ['tax_year'],
            ),
            self::buildDescriptor(
                name: 'aifina_create_payment_draft',
                logical: 'aifina.create_payment_draft',
                operationId: 'aifina.payment.create_draft',
                handlerFqcn: 'FlexCrm\\Modules\\McpHub\\Application\\Actions\\AifinaCreatePaymentDraftAction',
                module: 'aifina',
                ownerCell: 'federated',
                description: 'Create an unsigned payment order draft in iFina gated by 2-phase HITL ConfirmationGate.',
                pinned: false,
                riskMode: 'mutate_hitl',
                tariffSlot: 'app:accounting',
                tariffFeature: 'aifina.core.enabled',
                appSeat: 'app:accounting',
                permissions: ['aifina.payment.create'],
                inputProperties: [
                    'counterparty_ref' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 128],
                    'amount_minor' => ['type' => 'integer', 'minimum' => 1],
                    'vat_rate_code' => ['type' => 'string', 'maxLength' => 16],
                    'payment_purpose' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 210],
                    'due_date' => ['type' => 'string', 'format' => 'date'],
                ],
                required: ['counterparty_ref', 'amount_minor', 'vat_rate_code', 'payment_purpose', 'due_date'],
                fourEyes: true,
            ),
            self::buildDescriptor(
                name: 'aifina_post_primary_document',
                logical: 'aifina.post_primary_document',
                operationId: 'aifina.document.post_primary',
                handlerFqcn: 'FlexCrm\\Modules\\McpHub\\Application\\Actions\\AifinaPostPrimaryDocumentAction',
                module: 'aifina',
                ownerCell: 'federated',
                description: 'Post a verified primary accounting document to the iFina ledger via 2-phase HITL.',
                pinned: false,
                riskMode: 'mutate_hitl',
                tariffSlot: 'app:accounting',
                tariffFeature: 'aifina.core.enabled',
                appSeat: 'app:accounting',
                permissions: ['aifina.document.post'],
                inputProperties: [
                    'primary_doc_ref' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 128],
                    'posting_date' => ['type' => 'string', 'format' => 'date'],
                    'total_amount_minor' => ['type' => 'integer', 'minimum' => 0],
                ],
                required: ['primary_doc_ref', 'posting_date', 'total_amount_minor'],
                fourEyes: true,
            ),
            self::buildDescriptor(
                name: 'aifina_issue_upd_document',
                logical: 'aifina.issue_upd_document',
                operationId: 'aifina.upd.issue_document',
                handlerFqcn: 'FlexCrm\\Modules\\McpHub\\Application\\Actions\\AifinaIssueUpdDocumentAction',
                module: 'aifina',
                ownerCell: 'federated',
                description: 'Issue a statutory UPD 5.03 universal transfer document in iFina via 2-phase HITL.',
                pinned: false,
                riskMode: 'mutate_hitl',
                tariffSlot: 'app:accounting',
                tariffFeature: 'aifina.upd.enabled',
                appSeat: 'app:accounting',
                permissions: ['aifina.upd.issue'],
                inputProperties: [
                    'source_basis_ref' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 128],
                    'upd_status_code' => ['type' => 'integer', 'enum' => [1, 2]],
                    'total_with_vat_minor' => ['type' => 'integer', 'minimum' => 1],
                ],
                required: ['source_basis_ref', 'upd_status_code', 'total_with_vat_minor'],
                fourEyes: true,
            ),
        ];
    }

    private function risk(stdClass $descriptor): ?ToolRiskClass
    {
        if (is_string($descriptor->risk_mode ?? null)) {
            return match ($descriptor->risk_mode) {
                'read' => ToolRiskClass::Read,
                'mutate_auto' => ToolRiskClass::MutateReversible,
                'mutate_hitl' => ToolRiskClass::MutateIrreversible,
                default => null,
            };
        }
        if (is_string($descriptor->risk_class ?? null)) {
            return ToolRiskClass::tryFrom($descriptor->risk_class);
        }

        return match ($descriptor->read_only ?? null) {
            true => ToolRiskClass::Read,
            false => ($descriptor->destructive ?? false) === true ? ToolRiskClass::MutateIrreversible : ToolRiskClass::MutateReversible,
            default => null,
        };
    }

    /**
     * @param list<string> $permissions
     * @param array<string, array<string, mixed>> $inputProperties
     * @param list<string> $required
     * @param ?array<string, mixed> $outputSchema
     * @return array<string, mixed>
     */
    private static function buildDescriptor(
        string $name,
        string $logical,
        string $operationId,
        string $handlerFqcn,
        string $module,
        string $ownerCell,
        string $description,
        bool $pinned,
        string $riskMode,
        string $tariffSlot,
        ?string $tariffFeature,
        ?string $appSeat,
        array $permissions,
        array $inputProperties,
        array $required,
        bool $fourEyes = false,
        ?array $outputSchema = null,
    ): array {
        $inputSchema = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $inputProperties,
        ];
        if ($required !== []) {
            $inputSchema['required'] = $required;
        }

        $isFederated = $ownerCell === 'federated';
        $isHitl = $riskMode === 'mutate_hitl';

        return [
            'schema_version' => 2,
            'name' => $name,
            'x-flexcrm-logical-tool' => $logical,
            'operation_id' => $operationId,
            'handler_fqcn' => $handlerFqcn,
            'module' => $module,
            'owner_cell' => $ownerCell,
            'description' => $description,
            'pinned' => $pinned,
            'deferred' => ! $pinned,
            'cache_scope' => 'principal',
            'risk_mode' => $riskMode,
            'annotations' => [
                'readOnlyHint' => $riskMode === 'read',
                'destructiveHint' => $isHitl,
                'idempotentHint' => $riskMode === 'read' || $isHitl,
                'openWorldHint' => $isFederated,
            ],
            'confirmation_policy' => [
                'mode' => $isHitl ? ($fourEyes ? 'always_two_phase' : 'required') : 'none',
                'ttl_seconds' => $isHitl ? 300 : null,
                'four_eyes_required' => $fourEyes,
            ],
            'required_tariff_slot' => $tariffSlot,
            'required_tariff_feature' => $tariffFeature,
            'required_app_seat' => $appSeat,
            'required_permissions' => $permissions,
            'taint_category' => $isFederated ? 'external_egress' : 'safe_internal',
            'schema_sha256' => $isFederated
                ? self::computeSchemaSha256($name, $description, $inputSchema)
                : null,
            'input_schema' => $inputSchema,
            'output_schema' => $outputSchema ?? [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'status' => ['type' => 'string'],
                ],
            ],
        ];
    }

    /**
     * Pinned Draft 2020-12 output schema for F01 (`apps/ai/config/federation/schemas/f01-deal-settlement.v1.schema.json`).
     *
     * @return array<string, mixed>
     */
    private static function f01DealSettlementOutputSchema(): array
    {
        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            '$id' => 'https://axiomasoft.dev/schemas/federation/f01-deal-settlement.v1.schema.json',
            'title' => 'F01 Deal Settlement Status Output Schema',
            'description' => 'Mandatory outputSchema for aifina_federation_get_deal_settlement_status (F01). All monetary amounts are decimal minor-unit strings (zero IEEE-754 floats). Fail-closed on missing or mismatched structuredContent vs content[0].text.',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'schema_version',
                'dealUuid',
                'orgId',
                'currency',
                'settlementState',
                'invoicedMinor',
                'paidMinor',
                'outstandingMinor',
                'advanceLockApplied',
                'asOfUtc',
            ],
            'properties' => [
                'schema_version' => [
                    'const' => 'aifina.federation.f01_settlement_status.v1',
                ],
                'dealUuid' => [
                    'type' => 'string',
                    'pattern' => '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$',
                ],
                'orgId' => [
                    'type' => 'string',
                    'pattern' => '^org_[0-7][0-9A-HJKMNP-TV-Z]{25}$',
                ],
                'currency' => [
                    'type' => 'string',
                    'pattern' => '^[A-Z]{3}$',
                ],
                'settlementState' => [
                    'type' => 'string',
                    'enum' => ['unbilled', 'open', 'partially_paid', 'paid', 'overpaid', 'disputed'],
                ],
                'invoicedMinor' => [
                    'type' => 'string',
                    'pattern' => '^-?(0|[1-9][0-9]{0,17})$',
                ],
                'paidMinor' => [
                    'type' => 'string',
                    'pattern' => '^-?(0|[1-9][0-9]{0,17})$',
                ],
                'outstandingMinor' => [
                    'type' => 'string',
                    'pattern' => '^-?(0|[1-9][0-9]{0,17})$',
                ],
                'advanceLockApplied' => [
                    'type' => 'boolean',
                ],
                'advanceLockRate' => [
                    'type' => ['string', 'null'],
                    'pattern' => '^[0-9]+(\\.[0-9]{1,8})?$',
                ],
                'invoices' => [
                    'type' => 'array',
                    'maxItems' => 100,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['docId', 'status', 'totalMinor', 'paidMinor'],
                        'properties' => [
                            'docId' => ['type' => 'string', 'pattern' => '^doc_[0-7][0-9A-HJKMNP-TV-Z]{25}$'],
                            'status' => ['type' => 'string', 'enum' => ['draft', 'issued', 'partially_paid', 'paid', 'void']],
                            'totalMinor' => ['type' => 'string', 'pattern' => '^-?(0|[1-9][0-9]{0,17})$'],
                            'paidMinor' => ['type' => 'string', 'pattern' => '^-?(0|[1-9][0-9]{0,17})$'],
                        ],
                    ],
                ],
                'asOfUtc' => [
                    'type' => 'string',
                    'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\\.[0-9]{1,6})?Z$',
                ],
            ],
        ];
    }
}

