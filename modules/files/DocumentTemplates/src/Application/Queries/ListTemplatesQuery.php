<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Queries;

use Closure;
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
 * MCP `templates_list_templates`: lists system templates (`КС-2`, `КС-3`, `Т-13`, `УПД`, `Счёт`)
 * and company templates visible to the active company scope.
 */
#[Operation(
    id: 'templates.templates.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'List system (KS-2, KS-3, T-13, UPD, Invoice) and company document templates.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/templates')]
#[ExposeWire(
    path: '/internal/v1/templates/templates/list',
    allowedCallers: ['files', 'crm', 'ai'],
    mutation: false,
)]
#[ExposeMcp(
    name: 'templates_list_templates',
    description: 'List system (KS-2, KS-3, T-13, UPD, Invoice) and company document templates.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission('templates.template.view')]
#[RequiresEntitlement(featureKey: 'templates.core.enabled', appSlot: 'plan:base')]
final readonly class ListTemplatesQuery
{
    /**
     * @param ?Closure(string, string, ?string, ?string, int): list<array<string, mixed>> $companyTemplateLoader
     */
    public function __construct(
        private ?Closure $companyTemplateLoader = null,
    ) {}

    #[\NoDiscard]
    public function execute(ListTemplatesInput $input, OperationContext $ctx): ListTemplatesOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentTemplatesProblems::fromCode('scope_required', 403);
        $limit = max(1, min(50, $input->limit));

        $items = [];
        if ($input->includeSystem) {
            foreach (self::systemTemplates() as $sys) {
                if ($input->entityType !== null && $sys['entity_scope'] !== $input->entityType) {
                    continue;
                }
                if ($input->engine !== null && $sys['engine'] !== $input->engine) {
                    continue;
                }
                $items[] = $sys;
            }
        }

        if ($this->companyTemplateLoader !== null) {
            $companyRows = ($this->companyTemplateLoader)(
                $ctx->accountId->value,
                $companyId,
                $input->entityType,
                $input->after,
                $limit,
            );
            foreach ($companyRows as $row) {
                $normalized = $this->normalizeTemplateRow($row);
                if ($input->engine !== null && $normalized['engine'] !== $input->engine) {
                    continue;
                }
                $items[] = $normalized;
            }
        }

        $items = array_slice($items, 0, $limit);

        return new ListTemplatesOutput(
            templates: $items,
            totalReturned: count($items),
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, code: string, title: string, engine: string, entity_scope: string, is_system: bool, output_formats: list<string>}
     */
    private function normalizeTemplateRow(array $row): array
    {
        $formats = [];
        if (is_array($row['output_formats'] ?? null)) {
            foreach ($row['output_formats'] as $fmt) {
                if (is_string($fmt) && $fmt !== '') {
                    $formats[] = $fmt;
                }
            }
        }

        return [
            'id' => is_string($row['id'] ?? null) ? $row['id'] : '',
            'code' => is_string($row['code'] ?? null) ? $row['code'] : '',
            'title' => is_string($row['title'] ?? null) ? $row['title'] : '',
            'engine' => is_string($row['engine'] ?? null) ? $row['engine'] : '',
            'entity_scope' => is_string($row['entity_scope'] ?? null) ? $row['entity_scope'] : '',
            'is_system' => (bool) ($row['is_system'] ?? false),
            'output_formats' => $formats !== [] ? $formats : ['pdf_a2b'],
        ];
    }

    /**
     * Canonical system templates bundled in `DocumentTemplates`.
     *
     * @return list<array{id: string, code: string, title: string, engine: string, entity_scope: string, is_system: bool, output_formats: list<string>}>
     */
    public static function systemTemplates(): array
    {
        return [
            [
                'id' => '01950000-0000-7000-8000-000000000101',
                'code' => 'ks-2',
                'title' => 'КС-2 · Акт о приёмке выполненных работ',
                'engine' => 'typst_system',
                'entity_scope' => 'construction.act',
                'is_system' => true,
                'output_formats' => ['pdf_a2b'],
            ],
            [
                'id' => '01950000-0000-7000-8000-000000000102',
                'code' => 'ks-3',
                'title' => 'КС-3 · Справка о стоимости выполненных работ и затрат',
                'engine' => 'typst_system',
                'entity_scope' => 'construction.act',
                'is_system' => true,
                'output_formats' => ['pdf_a2b'],
            ],
            [
                'id' => '01950000-0000-7000-8000-000000000103',
                'code' => 't-13',
                'title' => 'Т-13 · Табель учёта рабочего времени',
                'engine' => 'typst_system',
                'entity_scope' => 'attendance.timesheet',
                'is_system' => true,
                'output_formats' => ['pdf_a2b'],
            ],
            [
                'id' => '01950000-0000-7000-8000-000000000104',
                'code' => 'upd-5.03',
                'title' => 'УПД · Универсальный передаточный документ (формат 5.03)',
                'engine' => 'typst_system',
                'entity_scope' => 'commerce.invoice',
                'is_system' => true,
                'output_formats' => ['pdf_a2b'],
            ],
            [
                'id' => '01950000-0000-7000-8000-000000000105',
                'code' => 'invoice',
                'title' => 'Счёт на оплату',
                'engine' => 'typst_system',
                'entity_scope' => 'commerce.invoice',
                'is_system' => true,
                'output_formats' => ['pdf_a2b'],
            ],
        ];
    }
}

final readonly class ListTemplatesInput
{
    public function __construct(
        public ?string $entityType = null,
        public ?string $engine = null,
        public bool $includeSystem = true,
        public ?string $after = null,
        public int $limit = 50,
    ) {}
}

final readonly class ListTemplatesOutput
{
    /**
     * @param list<array<string, string|bool|list<string>>> $templates
     */
    public function __construct(
        public array $templates,
        public int $totalReturned,
    ) {}
}
