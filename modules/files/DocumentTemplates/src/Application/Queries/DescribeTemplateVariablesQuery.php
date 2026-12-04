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
    description: 'Describe JSON Schema of variables and EntityRegistry auto-mapping for a template.',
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
     */
    public function __construct(
        private FieldRedactor $redactor = new FieldRedactor(),
        private ?Closure $templateLoader = null,
        private ?Closure $entityMappingResolver = null,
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

        /** @var array<string, mixed> $rawSchema */
        $rawSchema = is_array($template['variables_schema'] ?? null)
            ? $template['variables_schema']
            : $this->defaultVariablesSchema((string) $template['code']);

        /** @var array<string, string> $rawMapping */
        $rawMapping = $this->entityMappingResolver !== null
            ? ($this->entityMappingResolver)($ctx->accountId->value, $companyId, (string) $template['entity_scope'])
            : (is_array($template['entity_mapping'] ?? null)
                ? $template['entity_mapping']
                : $this->defaultEntityMapping((string) $template['code']));

        // Apply FLS policy redaction when an FLS policy map is supplied so hidden variables never leak.
        $flsPolicy = $input->decodedFlsPolicy();
        if ($flsPolicy !== []) {
            $filteredProps = [];
            $properties = is_array($rawSchema['properties'] ?? null) ? $rawSchema['properties'] : [];
            $allowedKeys = [];
            foreach (array_keys($properties) as $propKey) {
                try {
                    $this->redactor->assertTemplateVariablesAllowed([(string) $propKey], $flsPolicy);
                    $filteredProps[(string) $propKey] = $properties[(string) $propKey];
                    $allowedKeys[(string) $propKey] = true;
                } catch (\Throwable) {
                    // Hidden by FLS — omit variable from schema and mapping.
                }
            }
            $rawSchema['properties'] = $filteredProps;
            if (is_array($rawSchema['required'] ?? null)) {
                $rawSchema['required'] = array_values(array_filter(
                    $rawSchema['required'],
                    static fn (mixed $req): bool => is_string($req) && isset($allowedKeys[$req]),
                ));
            }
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
     * @return array<string, mixed>
     */
    private function defaultVariablesSchema(string $code): array
    {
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
        public string $flsPolicyJson = '{}',
    ) {}

    /**
     * @param array<string, mixed> $flsPolicy
     */
    public static function withFlsPolicy(string $templateId, array $flsPolicy): self
    {
        return new self(
            templateId: $templateId,
            flsPolicyJson: json_encode($flsPolicy === [] ? new \stdClass() : $flsPolicy, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function decodedFlsPolicy(): array
    {
        $decoded = json_decode($this->flsPolicyJson, true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}

final readonly class DescribeTemplateVariablesOutput
{
    /**
     * @param array<string, string|bool|list<string>|array<string, string|list<string>|bool>> $variablesSchema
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
