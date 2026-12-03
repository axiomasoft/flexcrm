<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Presentation\Projection;

use FlexCrm\Modules\SmartProcesses\Application\Queries\GetSmartRecordCardOutput;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\CardLayout;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\SmartProcessRecord;

/**
 * Presentation projector for Smart Process record cards:
 * - Deterministically selects the most specific `CardLayout` for `(company_id, entity_type, pipeline_id, active_role_id)`
 * - Recursively applies 4-contour FLS (`Hidden` fields stripped from values & tabs/sections, `Masked` masked, `_fls_masked_fields` emitted)
 */
final readonly class SmartRecordCardProjector
{
    /**
     * Projects a record against candidate CardLayouts and role FLS policies.
     *
     * @param list<CardLayout> $candidateLayouts
     * @param list<array{field_uid: string, role_id?: string, read_access: string, write_access: string, query_access: string, export_mcp_rag_access: string, mask_strategy?: ?string}> $flsPolicies
     * @return array{
     *     record_id: string,
     *     entity_type_key: string,
     *     title: string,
     *     pipeline_id: ?string,
     *     stage_id: ?string,
     *     owner_user_id: string,
     *     version: int,
     *     layout_id: ?string,
     *     tabs: list<array<string, mixed>>,
     *     fields: array<string, mixed>,
     *     kanban_preview_fields: list<string>,
     *     quick_create_fields: list<string>,
     *     guest_safe_fields: list<string>,
     *     _fls_masked_fields: list<string>
     * }
     */
    #[\NoDiscard]
    public function project(
        SmartProcessRecord $record,
        string $entityTypeKey,
        array $candidateLayouts,
        array $flsPolicies,
        ?string $activeRoleId,
        bool $isGuest = false,
        bool $isExportOrMcp = false,
    ): array {
        $selectedLayout = CardLayout::selectBest($candidateLayouts, $record->pipelineId, $activeRoleId);
        $effectiveLayout = $selectedLayout ?? new CardLayout(
            id: '',
            companyId: $record->companyId,
            entityType: $entityTypeKey,
            pipelineId: $record->pipelineId,
            activeRoleId: $activeRoleId,
        );

        /** @var array<string, array{read_access: string, write_access: string, query_access: string, export_mcp_rag_access: string, mask_strategy?: ?string}> $flsByUid */
        $flsByUid = [];
        foreach ($flsPolicies as $policy) {
            if (isset($policy['role_id']) && $activeRoleId !== null && $policy['role_id'] !== $activeRoleId) {
                continue;
            }
            $flsByUid[$policy['field_uid']] = [
                'read_access' => $policy['read_access'],
                'write_access' => $policy['write_access'],
                'query_access' => $policy['query_access'],
                'export_mcp_rag_access' => $policy['export_mcp_rag_access'],
                'mask_strategy' => $policy['mask_strategy'] ?? null,
            ];
        }

        $projected = $effectiveLayout->projectFieldsWithFls(
            customFields: $record->customFields,
            flsByFieldUid: $flsByUid,
            isGuest: $isGuest,
            isExportOrMcp: $isExportOrMcp,
        );

        return [
            'record_id' => $record->id,
            'entity_type_key' => $entityTypeKey,
            'title' => $record->title,
            'pipeline_id' => $record->pipelineId,
            'stage_id' => $record->stageId,
            'owner_user_id' => $record->ownerUserId,
            'version' => $record->version,
            'layout_id' => $selectedLayout?->id,
            'tabs' => $projected['tabs'],
            'fields' => $projected['fields'],
            'kanban_preview_fields' => $projected['kanban_preview_fields'],
            'quick_create_fields' => $projected['quick_create_fields'],
            'guest_safe_fields' => $projected['guest_safe_fields'],
            '_fls_masked_fields' => $projected['_fls_masked_fields'],
        ];
    }

    /**
     * @param list<CardLayout> $candidateLayouts
     * @param list<array{field_uid: string, role_id?: string, read_access: string, write_access: string, query_access: string, export_mcp_rag_access: string, mask_strategy?: ?string}> $flsPolicies
     */
    #[\NoDiscard]
    public function projectToOutput(
        SmartProcessRecord $record,
        string $entityTypeKey,
        array $candidateLayouts,
        array $flsPolicies,
        ?string $activeRoleId,
        bool $isGuest = false,
        bool $isExportOrMcp = false,
    ): GetSmartRecordCardOutput {
        $card = $this->project(
            record: $record,
            entityTypeKey: $entityTypeKey,
            candidateLayouts: $candidateLayouts,
            flsPolicies: $flsPolicies,
            activeRoleId: $activeRoleId,
            isGuest: $isGuest,
            isExportOrMcp: $isExportOrMcp,
        );

        return new GetSmartRecordCardOutput(
            recordId: $card['record_id'],
            entityTypeKey: $card['entity_type_key'],
            title: $card['title'],
            pipelineId: $card['pipeline_id'],
            stageId: $card['stage_id'],
            ownerUserId: $card['owner_user_id'],
            version: $card['version'],
            layoutId: $card['layout_id'],
            tabsSchemaJson: json_encode($card['tabs'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            fieldsJson: json_encode(
                $card['fields'] === [] ? (object) [] : $card['fields'],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ),
            kanbanPreviewFields: $card['kanban_preview_fields'],
            quickCreateFields: $card['quick_create_fields'],
            guestSafeFields: $card['guest_safe_fields'],
            _fls_masked_fields: $card['_fls_masked_fields'],
        );
    }
}
