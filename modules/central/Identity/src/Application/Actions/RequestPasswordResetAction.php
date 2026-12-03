<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdGenerator;
use FlexCrm\Modules\Identity\Application\Ports\PasswordResetDelivery;
use FlexCrm\Modules\Identity\Application\Ports\PasswordResetRepository;
use FlexCrm\Modules\Identity\Domain\ResetToken;

final readonly class RequestPasswordResetAction
{
    public function __construct(
        private PasswordResetRepository $resets,
        private PasswordResetDelivery $delivery,
        private IdGenerator $ids,
        private Clock $clock,
    ) {}

    /** Identical synchronous work for all addresses. The queue contains encrypted, short-lived data. */
    public function execute(string $email): void
    {
        $id = $this->ids->uuidV7();
        $token = ResetToken::issue($id, $this->delivery->signingKey());
        $this->resets->enqueue(
            $id,
            $this->delivery->encryptPayload($email, $token),
            hash('sha256', $token),
            $this->clock->now()->modify('+30 minutes'),
        );
    }
}
