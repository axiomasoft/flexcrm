<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;
use FlexCrm\Modules\Identity\Application\Ports\SessionRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Application\Services\RevocationCoordinator;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use SensitiveParameter;
use Throwable;

final readonly class RotateSessionAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private MembershipRepository $memberships,
        private SessionRepository $sessions,
        private RevocationCoordinator $revocations,
        private Ed25519AssertionIssuer $assertions,
        private Clock $clock,
    ) {}

    /** @return array<string, mixed> */
    public function execute(#[SensitiveParameter] string $token): array
    {
        $this->transactions->refuseInsideTransaction('identity_proof_unavailable');
        if (preg_match('/\Aflx_refresh_[a-f0-9]{64}\z/', $token) !== 1) {
            throw self::invalidRefresh();
        }
        $digest = hash('sha256', $token);
        $identity = $this->sessions->findRefreshTokenIdentityByDigest($digest);
        if ($identity === null) {
            throw self::invalidRefresh();
        }
        // Process reuse even when signing is unavailable. Only the rotation branch needs a signer.
        $key = null;
        try {
            $key = $this->assertions->prepare();
        } catch (Throwable) {
            $key = null;
        }

        try {
            $result = $this->transactions->transaction(function () use ($identity, $digest, $key): ?array {
                $principal = $this->identities->lockActiveById($identity);
                $row = $this->sessions->findRefreshTokenByDigest($digest) ?? throw self::invalidRefresh();
                $now = $this->clock->now();
                if (strtotime((string) $row->expires_at) <= $now->getTimestamp()) {
                    throw self::invalidRefresh();
                }
                if ($row->rotated_at !== null) {
                    if (!$this->sessions->hasReuseDetectedInFamily($identity, $row->token_family_id)) {
                        $this->sessions->markRefreshTokenReuseDetected($digest, $now);
                        $this->revocations->bumpGlobal($identity, 'token_reuse_detected');
                    }

                    return null;
                }
                if ($row->revoked_at !== null || (int) $row->issued_global_epoch !== (int) $principal->global_revocation_epoch) {
                    throw self::invalidRefresh();
                }
                $session = $this->sessions->findLiveSession($identity, $row->session_id, $now)
                    ?? throw IdentityProblems::forCode('unauthenticated', 401);
                $response = [];
                if ($session->active_account_id !== null) {
                    $membership = $this->memberships->requireActiveAccount($identity, $session->active_account_id);
                    $signingKey = $key ?? throw IdentityProblems::forCode('identity_proof_unavailable', 503);
                    $response = [
                        'account_id' => $membership->account_id,
                        'expires_in' => Ed25519AssertionIssuer::TTL,
                        'assertion' => $this->assertions->issue(
                            $signingKey,
                            $principal->id,
                            $membership->account_id,
                            (int) $principal->global_revocation_epoch,
                            (int) $membership->account_revocation_epoch,
                            (int) $membership->policy_epoch,
                            $now->getTimestamp(),
                        ),
                    ];
                }
                $this->sessions->markRefreshTokenRotated($digest, $now);
                $next = 'flx_refresh_'.bin2hex(random_bytes(32));
                $this->sessions->createRefreshToken([
                    'token_digest' => hash('sha256', $next),
                    'token_family_id' => $row->token_family_id,
                    'session_id' => $row->session_id,
                    'identity_id' => $identity,
                    'oauth_client_id' => $row->oauth_client_id,
                    'device_id' => $row->device_id,
                    'issued_global_epoch' => $row->issued_global_epoch,
                    'expires_at' => $row->expires_at,
                    'parent_token_id' => $row->id,
                ]);

                return ['refresh_token' => $next] + $response;
            });
        } finally {
            if (is_array($key) && is_string($key['key'] ?? null)) {
                sodium_memzero($key['key']);
            }
        }

        return $result ?? throw IdentityProblems::forCode('token_reuse_detected', 401);
    }

    private static function invalidRefresh(): DomainProblem
    {
        return IdentityProblems::forCode('invalid_refresh_token', 401);
    }
}
