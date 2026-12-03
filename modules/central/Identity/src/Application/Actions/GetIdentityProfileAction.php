<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;

final readonly class GetIdentityProfileAction
{
    public function __construct(private IdentityRepository $identities) {}

    /** @return array<string, mixed> */
    public function execute(string $identity): array
    {
        $row = $this->identities->findActiveById($identity)
            ?? throw IdentityProblems::forCode('unauthenticated', 401);

        return [
            'identity_id' => $row->id,
            'profile_version' => (int) $row->profile_version,
            'full_name' => $row->full_name,
            'email' => $row->primary_email,
            'phone' => $row->phone,
            'locale' => $row->default_locale,
            'timezone' => $row->timezone,
        ];
    }
}
