<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\TwoFactorProvider;
use FlexCrm\Modules\Identity\Application\Ports\TwoFactorRepository;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexChassis\Kernel\Problem\DomainProblem;

final readonly class VerifyTwoFactorAction
{
    public function __construct(
        private TwoFactorRepository $twoFactor,
        private TwoFactorProvider $provider,
    ) {}

    /** The caller holds the identity row lock inside an active transaction. */
    public function execute(object $user, ?string $code, ?string $recovery): void
    {
        if (!$user->mfa_enabled) {
            throw self::invalid();
        }
        if ($code !== null) {
            $this->twoFactor->updateLastStep($user->id, $this->verifyTotpStep($user, $code));

            return;
        }
        $hash = hash('sha256', $recovery ?? '');
        $hashes = json_decode((string) $user->mfa_recovery_hashes, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($hashes)) {
            throw self::invalid();
        }
        foreach ($hashes as $index => $expected) {
            if (is_string($expected) && hash_equals($expected, $hash)) {
                unset($hashes[$index]);
                $this->twoFactor->updateRecoveryHashes($user->id, array_values($hashes));

                return;
            }
        }

        throw self::invalid();
    }

    public function verifyTotpStep(object $user, string $code): int
    {
        if (!is_string($user->mfa_secret) || preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            throw self::invalid();
        }
        $secret = $this->provider->decryptSecret($user->mfa_secret);
        $step = $this->provider->verifyCodeNewer($secret, $code, (int) ($user->mfa_last_step ?? 0), 1);
        if (!is_int($step)) {
            throw self::invalid();
        }

        return $step;
    }

    private static function invalid(): DomainProblem
    {
        return IdentityProblems::forCode('invalid_two_factor_code', 422);
    }
}
