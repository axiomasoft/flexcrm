<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\ClockPort;
use FlexCrm\Modules\Identity\Application\Ports\IdGeneratorPort;
use FlexCrm\Modules\Identity\Application\Ports\PasswordResetDeliveryPort;
use FlexCrm\Modules\Identity\Application\Ports\PasswordResetRepositoryPort;
use FlexCrm\Modules\Identity\Domain\ResetToken;

final readonly class RequestPasswordResetAction
{
    public function __construct(
        private PasswordResetRepositoryPort $resets,
        private PasswordResetDeliveryPort $delivery,
        private IdGeneratorPort $ids,
        private ClockPort $clock,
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
