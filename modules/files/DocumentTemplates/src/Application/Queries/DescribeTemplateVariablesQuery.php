<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Queries;

use Closure;
use FlexCrm\Modules\DocumentTemplates\Application\Services\FieldRedactor;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * MCP `templates_describe_template_variables`: returns JSON Schema of template variables
 * and `EntityRegistry` auto-mapping (filtering out FLS-hidden fields via `FieldRedactor`).
 */
#[Operation(
    id: 'templates.templates.describe_variables',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Return JSON Schema of template variables and EntityRegistry auto-mapping.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/templates/{templateId}/variables')]
#[ExposeWire(
    path: '/internal/v1/templates/templates/describe-variables',
    allowedCallers: ['files', 'crm', 'ai'],
    mutation: false,
)]
#[ExposeMcp(
    name: 'templates_describe_template_variables',
    description: 'Return JSON Schema of template variables and EntityRegistry auto-mapping.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission('templates.template.view')]
#[RequiresEntitlement(featureKey: 'templates.core.enabled', appSlot: 'plan:base')]
final readonly class DescribeTemplateVariablesQuery
{
    /**
     * @param ?Closure(string, string, string): ?array<string, mixed> $templateLoader
     * @param ?Closure(string, string, string): array<string, string> $entityMappingResolver
     * @param ?Closure(string, string, string, OperationContext): array<string, mixed> $flsPolicyResolver
     */
    public function __construct(
        private FieldRedactor $redactor = new FieldRedactor(),
        private ?Closure $templateLoader = null,
        private ?Closure $entityMappingResolver = null,
        private ?Closure $flsPolicyResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(DescribeTemplateVariablesInput $input, OperationContext $ctx): DescribeTemplateVariablesOutput
    {
        if (trim($input->templateId) === '') {
            throw DocumentTemplatesProblems::fromCode('validation_failed', 422, 'templateId or code is required.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentTemplatesProblems::fromCode('scope_required', 403);
        $template = $this->resolveTemplate($ctx->accountId->value, $companyId, $input->templateId);

        if ($template === null) {
            throw DocumentTemplatesProblems::fromCode('template_not_found', 404, 'Document template not found.');
        }

        $rawSchema = is_array($template['variables_schema'] ?? null)
            ? $this->normalizeVariablesSchema($template['variables_schema'])
            : $this->defaultVariablesSchema((string) $template['code']);

        /** @var array<string, string> $rawMapping */
        $rawMapping = $this->entityMappingResolver !== null
            ? ($this->entityMappingResolver)($ctx->accountId->value, $companyId, (string) $template['entity_scope'])
            : (is_array($template['entity_mapping'] ?? null)
                ? $this->normalizeEntityMapping($template['entity_mapping'])
                : $this->defaultEntityMapping((string) $template['code']));

        // Apply FLS policy redaction when an FLS policy map is supplied so hidden variables never leak.
        $flsPolicy = $this->flsPolicyResolver !== null
            ? ($this->flsPolicyResolver)($ctx->accountId->value, $companyId, (string) $template['entity_scope'], $ctx)
            : [];
        if ($flsPolicy !== []) {
            $filteredProps = [];
            $allowedKeys = [];
            foreach ($rawSchema['properties'] as $propKey => $propSchema) {
                try {
                    $this->redactor->assertTemplateVariablesAllowed([$propKey], $flsPolicy);
                    $filteredProps[$propKey] = $propSchema;
                    $allowedKeys[$propKey] = true;
                } catch (\Throwable) {
                    // Hidden by FLS — omit variable from schema and mapping.
                }
            }
            $rawSchema['properties'] = $filteredProps;
            $rawSchema['required'] = array_values(array_filter(
                $rawSchema['required'],
                static fn (string $req): bool => isset($allowedKeys[$req]),
            ));
            $rawMapping = array_intersect_key($rawMapping, $allowedKeys);
        }

        return new DescribeTemplateVariablesOutput(
            templateId: (string) $template['id'],
            code: (string) $template['code'],
            engine: (string) $template['engine'],
            entityScope: (string) $template['entity_scope'],
            variablesSchema: $rawSchema,
            entityMapping: $rawMapping,
        );
    }

    /**
     * @return ?array<string, mixed>
     */
    private function resolveTemplate(string $accountId, string $companyId, string $idOrCode): ?array
    {
        foreach (ListTemplatesQuery::systemTemplates() as $sys) {
            if ($sys['id'] === $idOrCode || $sys['code'] === $idOrCode) {
                return $sys;
            }
        }

        if ($this->templateLoader !== null) {
            return ($this->templateLoader)($accountId, $companyId, $idOrCode);
        }

        return null;
    }

    /**
     * @return array{
     *   type: string,
     *   additionalProperties: bool,
     *   properties: array<string, array<string, string|int|list<string>|array<string, string>>>,
     *   required: list<string>
     * }
     */
    private function defaultVariablesSchema(string $code): array
    {
        /** @var array<string, array<string, string|int|list<string>|array<string, string>>> $commonProps */
        $commonProps = [
            'number' => ['type' => 'string', 'minLength' => 1],
            'date' => ['type' => 'string', 'format' => 'date'],
            'organization' => ['type' => 'string', 'minLength' => 1],
            'counterparty' => ['type' => 'string', 'minLength' => 1],
            'period' => ['type' => 'string'],
            'rows' => ['type' => 'array', 'items' => ['type' => 'string']],
            'total' => ['type' => 'string', 'pattern' => '^-?[0-9]+(\.[0-9]{2})?$'],
            'responsible' => ['type' => 'string'],
        ];

        if ($code === 't-13') {
            $commonProps['department'] = ['type' => 'string'];
        } elseif ($code === 'upd-5.03') {
            $commonProps['status'] = ['type' => 'string', 'enum' => ['1', '2']];
        }

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $commonProps,
            'required' => ['number', 'date', 'organization', 'counterparty'],
        ];
    }

    /**
     * @param array<array-key, mixed> $raw
     * @return array{
     *   type: string,
     *   additionalProperties: bool,
     *   properties: array<string, array<string, string|int|list<string>|array<string, string>>>,
     *   required: list<string>
     * }
     */
    private function normalizeVariablesSchema(array $raw): array
    {
        $props = [];
        if (is_array($raw['properties'] ?? null)) {
            foreach ($raw['properties'] as $propName => $propSpec) {
                if (! is_array($propSpec)) {
                    continue;
                }
                /** @var array<string, string|int|list<string>|array<string, string>> $normalizedSpec */
                $normalizedSpec = [];
                foreach ($propSpec as $k => $v) {
                    $key = (string) $k;
                    if (is_string($v) || is_int($v)) {
                        $normalizedSpec[$key] = $v;
                    } elseif (is_array($v)) {
                        if (array_is_list($v)) {
                            $normalizedSpec[$key] = array_values(array_filter($v, is_string(...)));
                        } else {
                            $nested = [];
                            foreach ($v as $nk => $nv) {
                                if (is_string($nv)) {
                                    $nested[(string) $nk] = $nv;
                                }
                            }
                            $normalizedSpec[$key] = $nested;
                        }
                    }
                }
                $props[(string) $propName] = $normalizedSpec;
            }
        }

        $required = [];
        if (is_array($raw['required'] ?? null)) {
            foreach ($raw['required'] as $req) {
                if (is_string($req) && $req !== '') {
                    $required[] = $req;
                }
            }
        }

        return [
            'type' => is_string($raw['type'] ?? null) ? $raw['type'] : 'object',
            'additionalProperties' => is_bool($raw['additionalProperties'] ?? null) ? $raw['additionalProperties'] : false,
            'properties' => $props,
            'required' => $required,
        ];
    }

    /**
     * @param array<array-key, mixed> $raw
     * @return array<string, string>
     */
    private function normalizeEntityMapping(array $raw): array
    {
        $out = [];
        foreach ($raw as $k => $v) {
            if (is_string($v)) {
                $out[(string) $k] = $v;
            }
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    private function defaultEntityMapping(string $code): array
    {
        return match ($code) {
            'ks-2', 'ks-3' => [
                'number' => 'entity.act_number',
                'date' => 'entity.act_date',
                'organization' => 'company.legal_name',
                'counterparty' => 'counterparty.legal_name',
                'period' => 'entity.period_label',
                'total' => 'entity.total_amount',
                'responsible' => 'responsible.full_name',
            ],
            't-13' => [
                'number' => 'entity.timesheet_number',
                'date' => 'entity.period_end',
                'organization' => 'company.legal_name',
                'period' => 'entity.period_label',
                'total' => 'entity.total_hours',
                'responsible' => 'responsible.full_name',
            ],
            default => [
                'number' => 'entity.document_number',
                'date' => 'entity.issued_at',
                'organization' => 'company.legal_name',
                'counterparty' => 'counterparty.legal_name',
                'total' => 'entity.total_amount',
                'responsible' => 'responsible.full_name',
            ],
        };
    }
}

final readonly class DescribeTemplateVariablesInput
{
    public function __construct(
        public string $templateId,
    ) {}
}

final readonly class DescribeTemplateVariablesOutput
{
    /**
     * @param array<string, string|bool|list<string>|array<string, array<string, string|int|list<string>|array<string, string>>>> $variablesSchema
     * @param array<string, string> $entityMapping
     */
    public function __construct(
        public string $templateId,
        public string $code,
        public string $engine,
        public string $entityScope,
        public array $variablesSchema,
        public array $entityMapping,
    ) {}
}
