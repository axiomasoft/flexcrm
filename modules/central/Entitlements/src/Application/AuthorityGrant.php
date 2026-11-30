<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application;

use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Contracts\VerifiedAuthorityGrant;
use InvalidArgumentException;

/** Created by a host boundary after it authenticates and authorizes the exact action. */
final readonly class AuthorityGrant implements VerifiedAuthorityGrant
{
    public function __construct(
        public string $spaceId,
        public string $accountId,
        public string $actorType,
        public string $actorId,
        public string $action,
        public ?string $serviceContext,
        public ?string $operationKey,
        public int $authorityEpoch,
        public int $sourceSequence,
        public DateTimeImmutable $checkedAt,
        public DateTimeImmutable $expiresAt,
        public string $digest,
    ) {
        $uuid = '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/';
        if (preg_match($uuid, $spaceId) !== 1 || preg_match($uuid, $accountId) !== 1
            || !in_array($actorType, ['identity', 'service'], true) || $actorId === '' || $action === ''
            || $authorityEpoch < 0 || $sourceSequence < 1 || $expiresAt <= $checkedAt
            || preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1) {
            throw new InvalidArgumentException('Invalid verified authority grant.');
        }
    }
}
