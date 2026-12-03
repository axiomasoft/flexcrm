<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityEventPublisher;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;

final readonly class UpdateProfileAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private IdentityEventPublisher $events,
        private Clock $clock,
        private GetIdentityProfileAction $getProfile,
    ) {}

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function execute(string $identity, array $changes): array
    {
        return $this->transactions->transaction(function () use ($identity, $changes): array {
            $this->identities->lockActiveById($identity);
            $fields = array_intersect_key($changes, array_flip(['full_name', 'phone', 'timezone']));
            if (array_key_exists('phone', $fields)) {
                $fields['phone_verified_at'] = null;
            }
            if (isset($changes['locale'])) {
                $fields['default_locale'] = $changes['locale'];
            }
            if ($fields !== []) {
                $version = $this->identities->incrementProfileVersion($identity, $fields, $this->clock->now());
                $this->events->append('identity.profile.synced', $identity, [
                    'identity_id' => $identity,
                    'profile_version' => $version,
                ]);
            }

            return $this->getProfile->execute($identity);
        });
    }
}
