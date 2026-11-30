<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\TwoFactorRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityDatabase;
use Illuminate\Database\Query\Builder;

final readonly class PostgresTwoFactorRepository implements TwoFactorRepositoryPort
{
    public function __construct(private IdentityDatabase $database) {}

    public function storePendingSecret(string $identity, string $encryptedSecret): void
    {
        $this->activeById($identity)->update([
            'mfa_secret' => $encryptedSecret,
            'mfa_last_step' => null,
        ]);
    }

    public function enableTwoFactor(string $identity, int $lastStep, array $recoveryHashes): void
    {
        $this->activeById($identity)->update([
            'mfa_enabled' => true,
            'mfa_last_step' => $lastStep,
            'mfa_recovery_hashes' => json_encode($recoveryHashes, JSON_THROW_ON_ERROR),
        ]);
    }

    public function updateLastStep(string $identity, int $lastStep): void
    {
        $this->activeById($identity)->update(['mfa_last_step' => $lastStep]);
    }

    public function updateRecoveryHashes(string $identity, array $recoveryHashes): void
    {
        $this->activeById($identity)->update([
            'mfa_recovery_hashes' => json_encode($recoveryHashes, JSON_THROW_ON_ERROR),
        ]);
    }

    public function disableTwoFactor(string $identity): void
    {
        $this->activeById($identity)->update([
            'mfa_enabled' => false,
            'mfa_secret' => null,
            'mfa_recovery_hashes' => '[]',
            'mfa_last_step' => null,
        ]);
    }

    private function activeById(string $identity): Builder
    {
        return $this->database->connection()
            ->table('identity.cp_identities')
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->where('id', $identity);
    }
}
