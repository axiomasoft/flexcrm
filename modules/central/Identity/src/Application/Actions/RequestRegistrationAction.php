<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdGenerator;
use FlexCrm\Modules\Identity\Application\Ports\RegistrationDelivery;
use FlexCrm\Modules\Identity\Application\Ports\RegistrationRepository;

final readonly class RequestRegistrationAction
{
    public function __construct(
        private RegistrationRepository $registrations,
        private RegistrationDelivery $delivery,
        private IdGenerator $ids,
        private Clock $clock,
    ) {}

    public function execute(string $email): void
    {
        $token = bin2hex(random_bytes(32));
        $this->registrations->enqueue(
            $this->ids->uuidV7(),
            hash('sha256', $token),
            $this->delivery->encrypt(trim($email), $token),
            $this->clock->now()->modify('+30 minutes'),
        );
    }
}
