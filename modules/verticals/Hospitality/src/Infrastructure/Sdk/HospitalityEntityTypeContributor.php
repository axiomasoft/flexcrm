<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Infrastructure\Sdk;

use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\Verticals\VerticalEntityTypeContributor;

/**
 * Contributes Hospitality PMS entity types (`hospitality.property`, `hospitality.reservation`,
 * `hospitality.folio`) with 152-FZ vs 402-FZ statutory retention profiles (1825 days).
 */
final readonly class HospitalityEntityTypeContributor implements VerticalEntityTypeContributor
{
    public const int STATUTORY_RETENTION_DAYS = 1825;

    public function verticalSlug(): string
    {
        return 'hospitality';
    }

    /**
     * @return list<EntityTypeDescriptor>
     */
    public function entityTypes(): array
    {
        return [
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('hospitality.property'),
                ownerCell: 'crm',
                qualifiedTable: 'vert_hospitality.htl_properties',
                displayName: 'Hotel Property',
                discussionProfile: new DiscussionProfile(enabled: true, autoCreateChannel: false),
                driveProfile: new DriveProfile(enabled: true, profileCode: 'entity_drive'),
                retentionProfile: new RetentionProfile(
                    defaultLegalBasis: '152fz_art21',
                    supportsLegalHold402Fz: false,
                    minRetentionDays: 0,
                ),
                supportsBoards: false,
                supportsSavedViews: true,
                requiredAppSlot: 'app:hospitality',
            ),
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('hospitality.reservation'),
                ownerCell: 'crm',
                qualifiedTable: 'vert_hospitality.htl_reservations',
                displayName: 'Hotel Reservation',
                discussionProfile: new DiscussionProfile(enabled: true, autoCreateChannel: false),
                driveProfile: new DriveProfile(enabled: true, profileCode: 'entity_drive'),
                retentionProfile: new RetentionProfile(
                    defaultLegalBasis: '152fz_vs_402fz_pseudonymize_pii_keep_ledger',
                    supportsLegalHold402Fz: true,
                    minRetentionDays: self::STATUTORY_RETENTION_DAYS,
                ),
                supportsBoards: true,
                supportsSavedViews: true,
                requiredAppSlot: 'app:hospitality',
            ),
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('hospitality.folio'),
                ownerCell: 'crm',
                qualifiedTable: 'vert_hospitality.htl_folios',
                displayName: 'Guest Folio',
                discussionProfile: new DiscussionProfile(enabled: false, autoCreateChannel: false),
                driveProfile: new DriveProfile(enabled: true, profileCode: 'entity_drive'),
                retentionProfile: new RetentionProfile(
                    defaultLegalBasis: '152fz_vs_402fz_pseudonymize_pii_keep_ledger',
                    supportsLegalHold402Fz: true,
                    minRetentionDays: self::STATUTORY_RETENTION_DAYS,
                ),
                supportsBoards: false,
                supportsSavedViews: true,
                requiredAppSlot: 'app:hospitality',
            ),
        ];
    }
}
