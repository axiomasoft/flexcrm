<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Entity;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Universal 2-segment EntityTypeKey (`<domain>.<entity>`, e.g. `sales.deal`, `construction.ks2_act`, `sp.tender`, `aifina.invoice`)
 * and immutable EntityRef eliminating all 10 hardcoded entity lists across Messenger, Files, Feed, Audit, Relations, and Boards.
 */
final readonly class EntityTypeKey
{
    private const string PATTERN = '/^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$/';

    public function __construct(public string $value)
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entities.invalid_entity_type',
                detail: 'Entity type key must match `<domain>.<entity>` format.',
                context: ['provided' => $value],
            );
        }
    }

    public function domain(): string
    {
        return explode('.', $this->value, 2)[0];
    }

    public function entity(): string
    {
        return explode('.', $this->value, 2)[1];
    }

    public function isSmartProcess(): bool
    {
        return str_starts_with($this->value, 'sp.');
    }
}

final readonly class EntityRef
{
    public function __construct(
        public EntityTypeKey $type,
        public string $id,
    ) {
        if ($id === '' || strlen($id) > 64) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entities.invalid_entity_id',
                detail: 'Entity identifier must be a non-empty string up to 64 characters.',
            );
        }
    }

    public static function fromStrings(string $type, string $id): self
    {
        return new self(new EntityTypeKey($type), $id);
    }

    public function toUrn(): string
    {
        return $this->type->value . ':' . $this->id;
    }
}

final readonly class DiscussionProfile
{
    public function __construct(
        public bool $enabled = true,
        public bool $autoCreateOnEntityCreate = false,
        public string $historyVisibility = 'full_on_grant', // 'full_on_grant' | 'joined_watermark'
        public bool $supportsExternalOmnichannel = false,
        public bool $archiveOnEntityClose = true,
    ) {}
}

final readonly class DriveProfile
{
    /**
     * @param list<string> $seedFolders Default folders created lazily when drive folder is provisioned
     */
    public function __construct(
        public bool $enabled = true,
        public string $profileCode = 'standard_entity',
        public array $seedFolders = [],
        public bool $supportsStatutoryLegalHold = false,
    ) {}
}

final readonly class EntityTypeDescriptor
{
    public function __construct(
        public EntityTypeKey $type,
        public string $authorityCell,
        public string $authorityWirePrefix, // e.g. `/internal/v1/sales/entities`
        public string $tariffSlot = 'plan:base',
        public bool $requiresPersonalAppSeat = false,
        public ?DiscussionProfile $discussion = null,
        public ?DriveProfile $drive = null,
        public bool $supportsBoards = false,
        public bool $supportsCustomFields = false,
        public bool $supportsRelations = true,
        public string $erasurePolicy = ' crypto_shred_or_anonymize', // 'crypto_shred_or_anonymize' | 'statutory_402fz_hold_5y'
    ) {}
}

interface EntityTypeContributor
{
    /**
     * @return list<EntityTypeDescriptor>
     */
    public function entityTypes(): array;
}
