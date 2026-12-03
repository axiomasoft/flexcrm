<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexCrm\Modules\Organization\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgUserRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\ProfileLookupPort;
use FlexCrm\Modules\Organization\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;

final readonly class SyncOrgUserAction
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
    public function execute(
        string $identityId,
        int $profileVersion,
        array $attributes = [],
        ?string $eventAccountId = null,
    ): bool {
        $userId = OrgIdentifier::assertUuid($identityId, 'identity_id');
        if ($profileVersion < 1) {
            throw new OrgValidationException('profile_version must be >= 1.');
        }

        if ($attributes === []) {
            if ($this->profileLookup === null || $eventAccountId === null || $this->tx->isActive()) {
                throw new OrgValidationException('Profile sync requires a lookup outside the tenant transaction.');
            }

            $profile = $this->profileLookup->fetchProfile($userId, $profileVersion, $eventAccountId);
            if ($profile['version'] < $profileVersion || $profile['attributes'] === []) {
                throw new OrgValidationException('The requested identity profile version is unavailable.');
            }
            $profileVersion = $profile['version'];
            $attributes = $profile['attributes'];
        }

        return $this->tx->run(
            fn (): bool => $this->users->syncProfileLww($userId, $profileVersion, $attributes),
        );
    }
}
