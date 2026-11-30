<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Application\Actions\ChangePasswordAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\DeliverPasswordResetAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\RedeemPasswordResetAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\RequestPasswordResetAction;
use SensitiveParameter;

final readonly class PasswordResets
{
    public function __construct(
        private RequestPasswordResetAction $requestAction,
        private DeliverPasswordResetAction $deliverAction,
        private RedeemPasswordResetAction $redeemAction,
        private ChangePasswordAction $changeAction,
    ) {}

    public function request(string $email): void
    {
        $this->requestAction->execute($email);
    }

    public function deliverNext(): bool
    {
        return $this->deliverAction->execute();
    }

    public function pruneExpired(): void
    {
        $this->deliverAction->pruneExpired();
    }

    public function redeem(string $email, #[SensitiveParameter] string $token, #[SensitiveParameter] string $password): void
    {
        $this->redeemAction->execute($email, $token, $password);
    }

    public function change(string $identity, #[SensitiveParameter] string $current, #[SensitiveParameter] string $password): void
    {
        $this->changeAction->execute($identity, $current, $password);
    }
}
