<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Application\Actions\DisableTwoFactorAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\EnrollTwoFactorAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\VerifyTwoFactorAction;
use Illuminate\Database\Connection;
use SensitiveParameter;

final readonly class TwoFactorService
{
    public function __construct(
        private EnrollTwoFactorAction $enrollAction,
        private VerifyTwoFactorAction $verifyAction,
        private DisableTwoFactorAction $disableAction,
    ) {}

    /** @return array<string, mixed> */
    public function enroll(string $identity, #[SensitiveParameter] string $password, ?string $code): array
    {
        return $this->enrollAction->execute($identity, $password, $code);
    }

    public function challenge(Connection $_db, object $user, ?string $code, ?string $recovery): void
    {
        $this->verifyAction->execute($user, $code, $recovery);
    }

    public function disable(string $identity, #[SensitiveParameter] string $password, ?string $code, ?string $recovery): void
    {
        $this->disableAction->execute($identity, $password, $code, $recovery);
    }
}
