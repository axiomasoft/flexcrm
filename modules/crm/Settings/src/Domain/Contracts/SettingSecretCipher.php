<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Domain\Contracts;

/**
 * @phpstan-type EncryptedSecretPayload array{
 *     ciphertext: string,
 *     nonce: string,
 *     key_version: int
 * }
 */
interface SettingSecretCipher
{
    /**
     * @return EncryptedSecretPayload
     */
    #[\NoDiscard]
    public function encrypt(
        #[\SensitiveParameter]
        string $plaintextJson,
        string $accountId,
        string $settingKey,
        string $scopeLevel,
        string $scopeRef,
    ): array;

    /**
     * @param array<string, mixed> $payload
     */
    #[\NoDiscard]
    public function decrypt(
        array $payload,
        string $accountId,
        string $settingKey,
        string $scopeLevel,
        string $scopeRef,
    ): string;
}
