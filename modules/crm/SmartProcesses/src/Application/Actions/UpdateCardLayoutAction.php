<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CardLayoutRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\CardLayout;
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
use JsonException;

/**
 * Validates and upserts a `smart_process.card_layouts` profile using PG 19 `UNIQUE NULLS NOT DISTINCT`.
 */
#[Operation(
    id: 'constructors.layouts.update',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Update or create a CardLayout profile per entity type, pipeline, and role.',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/constructors/entities/{entityType}/layout')]
#[ExposeWire(path: '/internal/v1/constructors/layouts/update', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'constructors_update_card_layout',
    description: 'Configure CardLayout tabs, kanban previews, quick-create and guest-safe fields (requires confirmation).',
    idempotentHint: true,
)]
#[RequiresPermission('smart_process.layout.manage')]
#[RequiresEntitlement(featureKey: 'smart_process.custom_create.enabled', appSlot: 'plan:base')]
final readonly class UpdateCardLayoutAction
{
    public function __construct(
        private CardLayoutRepository $layouts,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateCardLayoutInput $input, OperationContext $ctx): UpdateCardLayoutOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Updating a CardLayout requires an active company.',
        );

        $tabsSchema = self::decodeTabs($input->tabsSchemaJson);

        $layout = new CardLayout(
            id: UuidV7::generate()->toString(),
            companyId: $companyId,
            entityType: $input->entityType,
            pipelineId: $input->pipelineId,
            activeRoleId: $input->targetRoleId,
            tabsSchema: $tabsSchema,
            kanbanPreviewFields: $input->kanbanPreviewFields,
            quickCreateFields: $input->quickCreateFields,
            guestSafeFields: $input->guestSafeFields,
        );

        $stored = CardLayout::fromRow($this->layouts->upsert($layout->toRow()));

        return new UpdateCardLayoutOutput(
            layoutId: $stored->id,
            entityType: $stored->entityType,
            pipelineId: $stored->pipelineId,
            targetRoleId: $stored->activeRoleId,
            tabsSchemaJson: json_encode(
                $stored->tabsSchema,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ),
            kanbanPreviewFields: $stored->kanbanPreviewFields,
            quickCreateFields: $stored->quickCreateFields,
            guestSafeFields: $stored->guestSafeFields,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function decodeTabs(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_card_layout',
                detail: 'tabsSchemaJson must be valid JSON.',
                previous: $e,
            );
        }

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_card_layout',
                detail: 'tabsSchemaJson must be a JSON array.',
            );
        }

        $tabs = [];
        foreach ($decoded as $tab) {
            if (! is_array($tab)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_card_layout',
                    detail: 'Each entry in tabsSchemaJson must be a JSON object.',
                );
            }
            /** @var array<string, mixed> $tab */
            $tabs[] = $tab;
        }

        return $tabs;
    }
}
