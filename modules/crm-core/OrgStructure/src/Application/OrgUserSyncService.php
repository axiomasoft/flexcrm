<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application;

use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgUserRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\ProfileLookupPort;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;

final readonly class OrgUserSyncService
{
    public function __construct(
        private OrgTransactionPort $tx,
        private OrgUserRepositoryPort $users,
        private ?ProfileLookupPort $profileLookup = null,
    ) {}

    /**
     * Applies `identity.profile.synced` with strict LWW guard (`profile_version < $profileVersion`).
     *
     * @param  array{
     *     email?: string,
     *     phone?: ?string,
     *     full_name?: string,
     *     avatar_url?: ?string,
     *     locale?: string,
     *     timezone?: string
     * }  $attributes
     */
    public function syncProfile(string $identityId, int $profileVersion, array $attributes = []): bool
    {
        $userId = OrgIdentifier::assertUuid($identityId, 'identity_id');
        if ($profileVersion < 1) {
            throw new OrgValidationException('profile_version must be >= 1.');
        }

        // External profile lookup, if configured, executes strictly outside any DB transaction.
        $resolvedAttributes = $attributes;
        if ($resolvedAttributes === [] && $this->profileLookup !== null) {
            $resolvedAttributes = $this->profileLookup->fetchProfileAttributes($userId);
        }

        return $this->tx->run(
            fn (): bool => $this->users->syncProfileLww($userId, $profileVersion, $resolvedAttributes),
        );
    }
}
