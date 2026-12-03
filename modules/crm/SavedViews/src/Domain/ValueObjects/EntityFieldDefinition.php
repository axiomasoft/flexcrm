<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * Metadata descriptor for a queryable entity field resolved via `EntityFieldCatalog`.
 */
final readonly class EntityFieldDefinition
{
    public const array ALLOWED_PG_TYPES = ['text', 'bigint', 'numeric', 'timestamptz', 'date', 'uuid', 'boolean'];

    private const string IDENT_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    public function __construct(
        public string $fieldKey,
        public string $columnName,
        public string $pgType = 'text',
        public bool $filterable = true,
        public bool $sortable = true,
        public ?string $conditionalFlsSql = null,
    ) {
        if (preg_match(self::IDENT_PATTERN, $fieldKey) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid entity field key "%s".', $fieldKey));
        }

        if (preg_match(self::IDENT_PATTERN, $columnName) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid SQL column identifier "%s".', $columnName));
        }

        if (! in_array($pgType, self::ALLOWED_PG_TYPES, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported PostgreSQL column type "%s".', $pgType));
        }
    }
}
