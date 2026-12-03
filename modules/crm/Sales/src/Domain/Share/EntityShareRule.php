<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Share;

use InvalidArgumentException;

final class EntityShareRule
{
    public const ENTITY_TYPES = ['company', 'contact', 'deal'];
    public const ACCESS_LEVELS = ['read', 'collaborate'];

    public static function assertGrant(
        string $ownerCompanyId,
        string $sharedWithCompanyId,
        string $entityType,
        string $accessLevel,
    ): void {
        if ($ownerCompanyId === $sharedWithCompanyId) {
            throw new InvalidArgumentException('Cannot share an entity with the owning company.');
        }
        if (!in_array($entityType, self::ENTITY_TYPES, true) || !in_array($accessLevel, self::ACCESS_LEVELS, true)) {
            throw new InvalidArgumentException('Invalid CRM share parameters.');
        }
    }
}
