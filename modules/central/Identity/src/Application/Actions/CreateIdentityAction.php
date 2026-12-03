<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\Identity\Application\Ports\PasswordHasherPort;
use SensitiveParameter;

final readonly class CreateIdentityAction
{
    public function __construct(
        private IdentityRepositoryPort $identities,
        private PasswordHasherPort $hasher,
    ) {}

    /** Called from the internal provisioning path. Contact details never resolve an existing identity. */
    public function execute(string $email, string $name, ?string $phone, #[SensitiveParameter] ?string $password): string
    {
        return $this->identities->create(
            trim($email),
            trim($name),
            $phone,
            $password === null ? null : $this->hasher->hash($password),
        );
    }
}
