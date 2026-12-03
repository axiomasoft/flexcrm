<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Tests\Unit;

use FlexCrm\Modules\SmartProcesses\Domain\Entities\CardLayout;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\SmartProcessRecord;
use FlexCrm\Modules\SmartProcesses\Presentation\Projection\SmartRecordCardProjector;
use PHPUnit\Framework\TestCase;

final class SmartRecordCardProjectorTest extends TestCase
{
    private const string COMPANY = '0194f3a0-0102-7000-8000-000000000002';

    private const string TYPE_ID = '0194f3a0-0201-7000-8000-000000000001';

    private const string PIPELINE_ID = '0194f3a0-0202-7000-8000-000000000002';

    private const string STAGE_ID = '0194f3a0-0203-7000-8000-000000000003';

    private const string ROLE_SALES = '0194f3a0-0104-7000-8000-000000000004';

    private const string RECORD_ID = '0194f3a0-0301-7000-8000-000000000001';

    private const string OWNER_ID = '0194f3a0-0103-7000-8000-000000000003';

    public function test_projects_card_layout_and_masks_fls_fields(): void
    {
        $projector = new SmartRecordCardProjector();

        $globalLayout = new CardLayout(
            id: '0194f3a0-0400-7000-8000-000000000001',
            companyId: self::COMPANY,
            entityType: 'sp.contracts',
            pipelineId: null,
            activeRoleId: null,
            tabsSchema: [['key' => 'general', 'title' => 'General', 'fields' => ['f_01jpublic0001']]],
        );

        $specificLayout = new CardLayout(
            id: '0194f3a0-0400-7000-8000-000000000002',
            companyId: self::COMPANY,
            entityType: 'sp.contracts',
            pipelineId: self::PIPELINE_ID,
            activeRoleId: self::ROLE_SALES,
            tabsSchema: [
                [
                    'key' => 'main',
                    'title' => 'Contract Overview',
                    'sections' => [
                        [
                            'key' => 'financials',
                            'fields' => ['f_01jpublic0001', 'f_01jphone00002', 'f_01jsecret0003'],
                        ],
                    ],
                ],
            ],
            kanbanPreviewFields: ['f_01jpublic0001', 'f_01jsecret0003'],
            quickCreateFields: ['f_01jpublic0001', 'f_01jphone00002', 'f_01jsecret0003'],
            guestSafeFields: ['f_01jpublic0001'],
        );

        $record = new SmartProcessRecord(
            id: self::RECORD_ID,
            companyId: self::COMPANY,
            processTypeId: self::TYPE_ID,
            pipelineId: self::PIPELINE_ID,
            stageId: self::STAGE_ID,
            ownerUserId: self::OWNER_ID,
            title: 'Master Supply Contract',
            customFields: [
                'f_01jpublic0001' => 'DOG-001',
                'f_01jphone00002' => '+7 (999) 123-45-67',
                'f_01jsecret0003' => ['amount_minor' => 999000, 'currency' => 'RUB'],
            ],
            version: 3,
        );

        $flsPolicies = [
            [
                'field_uid' => 'f_01jphone00002',
                'role_id' => self::ROLE_SALES,
                'read_access' => 'masked',
                'write_access' => 'read_only',
                'query_access' => 'allowed',
                'export_mcp_rag_access' => 'masked',
                'mask_strategy' => 'phone_last4',
            ],
            [
                'field_uid' => 'f_01jsecret0003',
                'role_id' => self::ROLE_SALES,
                'read_access' => 'hidden',
                'write_access' => 'hidden',
                'query_access' => 'denied',
                'export_mcp_rag_access' => 'hidden',
                'mask_strategy' => null,
            ],
        ];

        $projected = $projector->project(
            record: $record,
            entityTypeKey: 'sp.contracts',
            candidateLayouts: [$globalLayout, $specificLayout],
            flsPolicies: $flsPolicies,
            activeRoleId: self::ROLE_SALES,
        );

        // Deterministic layout selection picks (pipeline_id, active_role_id) over global fallback
        self::assertSame($specificLayout->id, $projected['layout_id']);

        // Hidden field stripped from fields, sections, kanban preview, and quick create
        self::assertArrayNotHasKey('f_01jsecret0003', $projected['fields']);
        self::assertSame('DOG-001', $projected['fields']['f_01jpublic0001']);
        self::assertSame('***4567', $projected['fields']['f_01jphone00002']);
        self::assertSame(['f_01jphone00002'], $projected['_fls_masked_fields']);
        self::assertSame(['f_01jpublic0001', 'f_01jphone00002'], $projected['tabs'][0]['sections'][0]['fields']);
        self::assertSame(['f_01jpublic0001'], $projected['kanban_preview_fields']);
        self::assertSame(['f_01jpublic0001', 'f_01jphone00002'], $projected['quick_create_fields']);

        // Guest mode exposes only guest_safe_fields
        $guestCard = $projector->project(
            record: $record,
            entityTypeKey: 'sp.contracts',
            candidateLayouts: [$globalLayout, $specificLayout],
            flsPolicies: $flsPolicies,
            activeRoleId: self::ROLE_SALES,
            isGuest: true,
        );
        self::assertSame(['f_01jpublic0001' => 'DOG-001'], $guestCard['fields']);
    }

    public function test_strips_hidden_fields_recursively_across_nested_sections_and_emits_fls_masked_fields(): void
    {
        $projector = new SmartRecordCardProjector();

        $layout = new CardLayout(
            id: '0194f3a0-0400-7000-8000-000000000009',
            companyId: self::COMPANY,
            entityType: 'sp.contracts',
            pipelineId: null,
            activeRoleId: self::ROLE_SALES,
            tabsSchema: [
                [
                    'key' => 'deep',
                    'title' => 'Deep Tab',
                    'sections' => [
                        [
                            'key' => 'level_1',
                            'fields' => ['f_01jpublic0001', 'f_01jsecret0003'],
                            'sections' => [
                                [
                                    'key' => 'level_2',
                                    'fields' => ['f_01jphone00002', 'f_01jsecret0003'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        );

        $record = new SmartProcessRecord(
            id: self::RECORD_ID,
            companyId: self::COMPANY,
            processTypeId: self::TYPE_ID,
            pipelineId: self::PIPELINE_ID,
            stageId: self::STAGE_ID,
            ownerUserId: self::OWNER_ID,
            title: 'Nested Section Contract',
            customFields: [
                'f_01jpublic0001' => 'DOG-002',
                'f_01jphone00002' => '+7 (999) 123-45-67',
                'f_01jsecret0003' => 'TOP-SECRET',
            ],
            version: 1,
        );

        $flsPolicies = [
            [
                'field_uid' => 'f_01jphone00002',
                'role_id' => self::ROLE_SALES,
                'read_access' => 'masked',
                'write_access' => 'read_only',
                'query_access' => 'allowed',
                'export_mcp_rag_access' => 'masked',
                'mask_strategy' => 'phone_last4',
            ],
            [
                'field_uid' => 'f_01jsecret0003',
                'role_id' => self::ROLE_SALES,
                'read_access' => 'hidden',
                'write_access' => 'hidden',
                'query_access' => 'denied',
                'export_mcp_rag_access' => 'hidden',
                'mask_strategy' => null,
            ],
        ];

        $output = $projector->projectToOutput(
            record: $record,
            entityTypeKey: 'sp.contracts',
            candidateLayouts: [$layout],
            flsPolicies: $flsPolicies,
            activeRoleId: self::ROLE_SALES,
        );

        $tabs = $output->tabs();
        self::assertSame(['f_01jpublic0001'], $tabs[0]['sections'][0]['fields']);
        self::assertSame(['f_01jphone00002'], $tabs[0]['sections'][0]['sections'][0]['fields']);
        self::assertSame(['f_01jphone00002'], $output->_fls_masked_fields);

        $encoded = json_decode(json_encode($output, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($encoded);
        self::assertArrayHasKey('_fls_masked_fields', $encoded);
        self::assertSame(['f_01jphone00002'], $encoded['_fls_masked_fields']);
    }
}
