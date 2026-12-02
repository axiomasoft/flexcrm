<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Entity;

use FlexCrm\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;

/**
 * One item of an `entities.resolve_access_batch` request (`ADR-N12`), optionally fenced by the
 * minimal ACL version already observed by the caller.
 */
final readonly class EntityAccessRequestItem
{
    /**
     * @throws InvalidArgumentException when the minimal ACL version is negative
     */
    public function __construct(
        public EntityTypeKey $type,
        public UuidV7 $id,
        public ?int $minAclVersion = null,
    ) {
        if ($minAclVersion !== null && $minAclVersion < 0) {
            throw new InvalidArgumentException('EntityAccessRequestItem minAclVersion must be null or >= 0.');
        }
    }
}
