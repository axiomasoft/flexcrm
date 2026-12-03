<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Application\Ports\OrgUserRepository;
use FlexCrm\Modules\Organization\Application\Ports\ProfileLookup;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;

final readonly class SyncOrgUserAction
{
    public function __construct(
        private OrgTransaction $tx,
        private OrgUserRepository $users,
        private ?ProfileLookup $profileLookup = null,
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
            throw OrganizationProblems::validationFailed('profile_version must be >= 1.');
        }

        if ($attributes === []) {
            if ($this->profileLookup === null || $eventAccountId === null || $this->tx->isActive()) {
                throw OrganizationProblems::validationFailed('Profile sync requires a lookup outside the tenant transaction.');
            }

            $profile = $this->profileLookup->fetchProfile($userId, $profileVersion, $eventAccountId);
            if ($profile['version'] < $profileVersion || $profile['attributes'] === []) {
                throw OrganizationProblems::validationFailed('The requested identity profile version is unavailable.');
            }
            $profileVersion = $profile['version'];
            $attributes = $profile['attributes'];
        }

        return $this->tx->run(
            fn (): bool => $this->users->syncProfileLww($userId, $profileVersion, $attributes),
        );
    }
}
