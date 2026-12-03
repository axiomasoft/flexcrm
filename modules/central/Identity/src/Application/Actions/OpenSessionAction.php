<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdGenerator;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;
use FlexCrm\Modules\Identity\Application\Ports\SessionRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;

final readonly class OpenSessionAction
{
    private const CLIENT = 'flexcrm:central-idp';

    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private MembershipRepository $memberships,
        private SessionRepository $sessions,
        private IdGenerator $ids,
        private Clock $clock,
    ) {}

    /** @return array{session_id: string, secret: string, refresh_token: string} */
    public function execute(
        string $identity,
        int $epoch,
        string $passwordHash,
        ?string $ip,
        string $deviceName,
        bool $mfaVerified = false,
    ): array {
        return $this->transactions->transaction(function () use ($identity, $epoch, $passwordHash, $ip, $deviceName, $mfaVerified): array {
            $principal = $this->identities->lockActiveById($identity);
            if ((int) $principal->global_revocation_epoch !== $epoch
                || !hash_equals((string) ($principal->password_hash ?? ''), $passwordHash)
                || (bool) $principal->mfa_enabled !== $mfaVerified) {
                throw IdentityProblems::forCode('invalid_credentials', 401);
            }
            $now = $this->clock->now();
            $clientId = $this->sessions->ensureSpaOAuthClientId(self::CLIENT, 'Central IdP SPA');
            $sessionId = $this->ids->uuidV7();
            $deviceId = $this->ids->uuidV7();
            $secret = bin2hex(random_bytes(32));
            $account = $this->memberships->listActiveAccounts($identity)[0] ?? null;

            $this->sessions->createSession([
                'id' => $sessionId,
                'identity_id' => $identity,
                'device_id' => $deviceId,
                'session_token_digest' => hash('sha256', $secret),
                'issued_global_epoch' => $epoch,
                'active_account_id' => $account?->account_id,
                'active_company_id' => $account?->last_company_id,
                'ip_address' => $ip,
                'user_agent' => $deviceName,
                'idle_expires_at' => $now->modify('+2 hours'),
                'absolute_expires_at' => $now->modify('+30 days'),
            ]);

            $refreshToken = 'flx_refresh_'.bin2hex(random_bytes(32));
            $this->sessions->createRefreshToken([
                'token_digest' => hash('sha256', $refreshToken),
                'token_family_id' => $this->ids->uuidV7(),
                'session_id' => $sessionId,
                'identity_id' => $identity,
                'oauth_client_id' => $clientId,
                'device_id' => $deviceId,
                'issued_global_epoch' => $epoch,
                'expires_at' => $now->modify('+30 days'),
            ]);

            return [
                'session_id' => $sessionId,
                'secret' => $secret,
                'refresh_token' => $refreshToken,
            ];
        });
    }
}
