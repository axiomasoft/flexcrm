<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

interface TwoFactorRepositoryPort
{
    public function storePendingSecret(string $identity, string $encryptedSecret): void;

    /** @param list<string> $recoveryHashes */
    public function enableTwoFactor(string $identity, int $lastStep, array $recoveryHashes): void;

    public function updateLastStep(string $identity, int $lastStep): void;

    /** @param list<string> $recoveryHashes */
    public function updateRecoveryHashes(string $identity, array $recoveryHashes): void;

    public function disableTwoFactor(string $identity): void;
}
