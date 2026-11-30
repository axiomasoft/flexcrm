<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityEventPublisherPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;

final readonly class UpdateProfileAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private IdentityRepositoryPort $identities,
        private IdentityEventPublisherPort $events,
        private ClockPort $clock,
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
