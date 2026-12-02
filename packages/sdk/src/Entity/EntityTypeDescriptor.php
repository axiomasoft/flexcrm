<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Entity;

use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use InvalidArgumentException;

/**
 * AOT-compiled descriptor of one entity type registered in the `EntityTypeRegistry` (`ADR-N11`).
 *
 * The owning cell is the single `EntityAuthority` (`ADR-N12`) for the type.
 */
final readonly class EntityTypeDescriptor
{
    public const array OWNER_CELLS = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];

    private const string QUALIFIED_TABLE_PATTERN = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D';

    /**
     * @throws InvalidArgumentException when the owner cell, table, display name or app slot is invalid
     */
    public function __construct(
        public EntityTypeKey $typeKey,
        public string $ownerCell,
        public string $qualifiedTable,
        public string $displayName,
        public DiscussionProfile $discussionProfile,
        public DriveProfile $driveProfile,
        public RetentionProfile $retentionProfile,
        public bool $supportsBoards = false,
        public bool $supportsSavedViews = false,
        public ?string $requiredAppSlot = null,
    ) {
        if (! in_array($ownerCell, self::OWNER_CELLS, true)) {
            throw new InvalidArgumentException(sprintf(
                'EntityTypeDescriptor ownerCell "%s" must be one of: %s.',
                $ownerCell,
                implode(', ', self::OWNER_CELLS),
            ));
        }

        if (preg_match(self::QUALIFIED_TABLE_PATTERN, $qualifiedTable) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'EntityTypeDescriptor qualifiedTable "%s" must match <schema>.<table>.',
                $qualifiedTable,
            ));
        }

        if (trim($displayName) === '') {
            throw new InvalidArgumentException('EntityTypeDescriptor displayName must not be empty.');
        }

        if ($requiredAppSlot !== null && preg_match(RequiresEntitlement::APP_SLOT_PATTERN, $requiredAppSlot) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'EntityTypeDescriptor requiredAppSlot "%s" must match (plan|app|addon|pack):<slug> (CF-12).',
                $requiredAppSlot,
            ));
        }
    }
}
