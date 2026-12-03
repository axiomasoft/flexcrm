<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

interface SettingsCipherPort
{
    /**
     * @return array<string, mixed>
     */
    public function encrypt(
        mixed $plaintextValue,
        string $accountId,
        string $scopeLevel,
        ?string $companyId,
        ?string $userId,
        string $settingKey,
    ): array;

    /**
     * @param  array<string, mixed>  $envelope
     */
    public function decrypt(
        array $envelope,
        string $accountId,
        string $scopeLevel,
        ?string $companyId,
        ?string $userId,
        string $settingKey,
    ): mixed;
}
