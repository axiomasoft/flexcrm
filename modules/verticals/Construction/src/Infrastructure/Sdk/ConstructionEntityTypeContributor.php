<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Sdk;

use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCMS\Sdk\Entity\EntityTypeDescriptor;
use FlexCMS\Sdk\Entity\EntityTypeKey;
use FlexCMS\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\Verticals\VerticalEntityTypeContributor;

/**
 * Registers all 5 Construction entity types into the 10 core platform contours (`ADR-N11`, `ADR-N27`).
 */
final readonly class ConstructionEntityTypeContributor implements VerticalEntityTypeContributor
{
    public function verticalSlug(): string
    {
        return 'construction';
    }

    public function entityTypes(): array
    {
        return [
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('construction.site'),
                ownerApp: 'crm',
                qualifiedTable: 'vert_construction.cns_sites',
                displayName: 'Construction Site',
                retentionProfile: new RetentionProfile(
                    defaultLegalBasis: '402fz_art29',
                    supportsLegalHold402Fz: true,
                    minRetentionDays: 1825,
                ),
                supportsBoards: true,
                supportsSavedViews: true,
                requiredAppSlot: 'app:construction',
                extensions: [
                    'discussionProfile' => new DiscussionProfile(
                    enabled: true,
                    autoCreateChannel: true,
                    supportsInternalWhisper: true,
                    readOnlyOnMerge: true,
                ),
                    'driveProfile' => new DriveProfile(
                    enabled: true,
                    profileCode: 'construction_site_drive',
                    defaultSubfolders: ['estimates', 'drawings', 'ks2_ks3', 'photos'],
                    usesPrincipalGroupUrn: true,
                ),
                ],
            ),
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('construction.estimate'),
                ownerApp: 'crm',
                qualifiedTable: 'vert_construction.cns_estimates',
                displayName: 'Construction Estimate (421/pr)',
                retentionProfile: new RetentionProfile(
                    defaultLegalBasis: '402fz_art29',
                    supportsLegalHold402Fz: true,
                    minRetentionDays: 1825,
                ),
                supportsBoards: false,
                supportsSavedViews: true,
                requiredAppSlot: 'app:construction',
                extensions: [
                    'discussionProfile' => new DiscussionProfile(
                    enabled: true,
                    autoCreateChannel: false,
                    supportsInternalWhisper: true,
                    readOnlyOnMerge: true,
                ),
                    'driveProfile' => new DriveProfile(
                    enabled: true,
                    profileCode: 'construction_estimate_drive',
                    defaultSubfolders: ['source_gge', 'validation_reports'],
                    usesPrincipalGroupUrn: true,
                ),
                ],
            ),
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('construction.work_order'),
                ownerApp: 'crm',
                qualifiedTable: 'vert_construction.cns_work_orders',
                displayName: 'Construction Work Order',
                retentionProfile: new RetentionProfile(
                    defaultLegalBasis: '402fz_art29',
                    supportsLegalHold402Fz: true,
                    minRetentionDays: 1825,
                ),
                supportsBoards: true,
                supportsSavedViews: true,
                requiredAppSlot: 'app:construction',
                extensions: [
                    'discussionProfile' => new DiscussionProfile(
                    enabled: true,
                    autoCreateChannel: true,
                    supportsInternalWhisper: true,
                    readOnlyOnMerge: true,
                ),
                    'driveProfile' => new DriveProfile(
                    enabled: true,
                    profileCode: 'construction_work_order_drive',
                    defaultSubfolders: ['ks6a_evidence', 'executive_schemes'],
                    usesPrincipalGroupUrn: true,
                ),
                ],
            ),
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('construction.ks2_act'),
                ownerApp: 'crm',
                qualifiedTable: 'vert_construction.cns_ks2_acts',
                displayName: 'KS-2 Acceptance Act',
                retentionProfile: new RetentionProfile(
                    defaultLegalBasis: '402fz_art29',
                    supportsLegalHold402Fz: true,
                    minRetentionDays: 1825,
                ),
                supportsBoards: false,
                supportsSavedViews: true,
                requiredAppSlot: 'app:construction',
                extensions: [
                    'discussionProfile' => new DiscussionProfile(
                    enabled: true,
                    autoCreateChannel: false,
                    supportsInternalWhisper: true,
                    readOnlyOnMerge: true,
                ),
                    'driveProfile' => new DriveProfile(
                    enabled: true,
                    profileCode: 'construction_ks2_drive',
                    defaultSubfolders: ['signed_xml_691', 'printed_pdf'],
                    usesPrincipalGroupUrn: true,
                ),
                ],
            ),
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('construction.ks3_certificate'),
                ownerApp: 'crm',
                qualifiedTable: 'vert_construction.cns_ks3_certificates',
                displayName: 'KS-3 Cost Certificate',
                retentionProfile: new RetentionProfile(
                    defaultLegalBasis: '402fz_art29',
                    supportsLegalHold402Fz: true,
                    minRetentionDays: 1825,
                ),
                supportsBoards: false,
                supportsSavedViews: true,
                requiredAppSlot: 'app:construction',
                extensions: [
                    'discussionProfile' => new DiscussionProfile(
                    enabled: true,
                    autoCreateChannel: false,
                    supportsInternalWhisper: true,
                    readOnlyOnMerge: true,
                ),
                    'driveProfile' => new DriveProfile(
                    enabled: true,
                    profileCode: 'construction_ks3_drive',
                    defaultSubfolders: ['printed_pdf'],
                    usesPrincipalGroupUrn: true,
                ),
                ],
            ),
        ];
    }
}
