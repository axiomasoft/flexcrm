<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Application\Actions\ChallengeSessionAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\IssueAssertionAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\LogoutSessionAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\OpenSessionAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\ProveSessionAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\RotateSessionAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\SwitchAccountAction;
use SensitiveParameter;

final readonly class SessionService
{
    public function __construct(
        private ChallengeSessionAction $challengeAction,
        private OpenSessionAction $openAction,
        private ProveSessionAction $proveAction,
        private SwitchAccountAction $switchAccountAction,
        private IssueAssertionAction $issueAssertionAction,
        private RotateSessionAction $rotateAction,
        private LogoutSessionAction $logoutAction,
    ) {}

    /** @return array{0: object, 1: array{session_id: string, secret: string, refresh_token: string}} */
    public function challenge(string $identity, int $epoch, string $device, ?string $ip, ?string $code, ?string $recovery): array
    {
        return $this->challengeAction->execute($identity, $epoch, $device, $ip, $code, $recovery);
    }

    /** @return array{session_id: string, secret: string, refresh_token: string} */
    public function open(string $identity, int $epoch, string $passwordHash, ?string $ip, string $deviceName, bool $mfaVerified = false): array
    {
        return $this->openAction->execute($identity, $epoch, $passwordHash, $ip, $deviceName, $mfaVerified);
    }

    public function prove(string $identity, string $sessionId, #[SensitiveParameter] string $secret): object
    {
        return $this->proveAction->execute($identity, $sessionId, $secret);
    }

    /**
     * @param  array{kid: string, key: string}  $key
     * @return array{account_id: string, expires_in: int, assertion: string, company_id: ?string}
     */
    public function switchAccount(string $identity, string $sessionId, string $account, ?string $company, array $key): array
    {
        return $this->switchAccountAction->execute($identity, $sessionId, $account, $company, $key);
    }

    /**
     * @param  array{kid: string, key: string}  $key
     * @return array{account_id: string, expires_in: int, assertion: string}
     */
    public function mint(string $identity, string $sessionId, string $account, array $key): array
    {
        return $this->issueAssertionAction->execute($identity, $sessionId, $account, $key);
    }

    /** @return array<string, mixed> */
    public function rotate(#[SensitiveParameter] string $token): array
    {
        return $this->rotateAction->execute($token);
    }

    public function logout(string $identity, string $sessionId): void
    {
        $this->logoutAction->execute($identity, $sessionId);
    }
}
