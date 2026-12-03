<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Entities;

use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use InvalidArgumentException;

/**
 * Immutable domain representation of a tenant role in `access.acc_roles` (`ADR-N18`).
 *
 * @phpstan-import-type RoleRecord from RoleRepository
 */
final readonly class Role
{
    public const string SLUG_PATTERN = '/\A[a-z][a-z0-9_.-]{1,63}\z/';

    /** @var list<string> */
    public const array VALID_ARCHETYPES = [
        'system_account_owner',
        'system_company_admin',
        'system_department_head',
        'system_employee',
        'system_external_collaborator',
    ];

    public function __construct(
        public string $accountId,
        public string $id,
        public string $slug,
        public string $name,
        public ?string $archetype = null,
        public ?string $requiredAppSlot = null,
        public bool $isSystem = false,
        public bool $isArchived = false,
        public int $version = 1,
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
        if ($accountId === '' || $id === '') {
            throw new InvalidArgumentException('Role requires non-empty accountId and id.');
        }

        if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid role slug "%s".', $slug));
        }

        if (trim($name) === '') {
            throw new InvalidArgumentException('Role name must not be empty.');
        }

        if ($archetype !== null && !in_array($archetype, self::VALID_ARCHETYPES, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported role archetype "%s".', $archetype));
        }

        if ($requiredAppSlot !== null && preg_match('/\A(?:plan|app|addon|pack):[a-z][a-z0-9_]{1,47}\z/', $requiredAppSlot) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid requiredAppSlot "%s".', $requiredAppSlot));
        }

        if ($version < 1) {
            throw new InvalidArgumentException('Role version must be >= 1.');
        }
    }

    /**
     * @param RoleRecord $record
     */
    public static function fromRecord(array $record): self
    {
        return new self(
            accountId: $record['account_id'],
            id: $record['id'],
            slug: $record['slug'],
            name: $record['name'],
            archetype: $record['archetype'],
            requiredAppSlot: $record['required_app_slot'],
            isSystem: $record['is_system'],
            isArchived: $record['is_archived'],
            version: $record['version'],
            createdAt: $record['created_at'],
            updatedAt: $record['updated_at'],
        );
    }

    /**
     * @return RoleRecord
     */
    public function toRecord(): array
    {
        return [
            'account_id' => $this->accountId,
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'archetype' => $this->archetype,
            'required_app_slot' => $this->requiredAppSlot,
            'is_system' => $this->isSystem,
            'is_archived' => $this->isArchived,
            'version' => $this->version,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
