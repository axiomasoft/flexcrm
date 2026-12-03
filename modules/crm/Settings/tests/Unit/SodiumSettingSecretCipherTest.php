<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Settings\Infrastructure\Crypto\SodiumSettingSecretCipher;
use PHPUnit\Framework\TestCase;

final class SodiumSettingSecretCipherTest extends TestCase
{
    public function test_xchacha20_pae_roundtrip(): void
    {
        $keyV1 = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $keyV2 = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);

        $cipherV1 = new SodiumSettingSecretCipher(
            keysByVersion: [
                1 => 'base64:'.base64_encode($keyV1),
                2 => $keyV2,
            ],
            activeKeyVersion: 1,
        );

        $accountId = '0194f3a0-1000-7000-8000-000000000001';
        $settingKey = 'org.webhook.signing_secret';
        $scopeLevel = 'company';
        $scopeRef = '0194f3a0-2000-7000-8000-000000000002';
        $plaintextJson = '{"api_token":"sk_live_super_secret_987654321"}';

        $encrypted = $cipherV1->encrypt($plaintextJson, $accountId, $settingKey, $scopeLevel, $scopeRef);

        self::assertSame(1, $encrypted['key_version']);
        self::assertSame(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES, strlen($encrypted['nonce']));
        self::assertGreaterThan(strlen($plaintextJson), strlen($encrypted['ciphertext']));
        self::assertStringNotContainsString('sk_live_super_secret_987654321', $encrypted['ciphertext']);

        // Decrypt with v2-active cipher (verifies multi-version key ring support)
        $cipherV2 = new SodiumSettingSecretCipher(
            keysByVersion: [
                1 => $keyV1,
                2 => $keyV2,
            ],
            activeKeyVersion: 2,
        );

        $decrypted = $cipherV2->decrypt($encrypted, $accountId, $settingKey, $scopeLevel, $scopeRef);
        self::assertSame($plaintextJson, $decrypted);

        // Verify PAE injectivity: boundary shifting between pieces produces distinct AAD bytes
        $paeA = SodiumSettingSecretCipher::encodePae(['flexcrm-setting-v1', 'acc_a', 'mod.key_one', 'company', 'ref']);
        $paeB = SodiumSettingSecretCipher::encodePae(['flexcrm-setting-v1', 'acc_amod', '.key_one', 'company', 'ref']);
        self::assertNotSame($paeA, $paeB);
    }

    public function test_pae_rejects_ciphertext_transplantation_across_account_or_key(): void
    {
        $key = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $cipher = new SodiumSettingSecretCipher([1 => $key], 1);

        $accountA = '0194f3a0-1111-7000-8000-000000000001';
        $accountB = '0194f3a0-2222-7000-8000-000000000002';
        $companyA = '0194f3a0-3333-7000-8000-000000000003';
        $companyB = '0194f3a0-4444-7000-8000-000000000004';
        $secretLiteral = 'whsec_ultra_confidential_token_value';

        $payload = $cipher->encrypt(
            plaintextJson: json_encode($secretLiteral, JSON_THROW_ON_ERROR),
            accountId: $accountA,
            settingKey: 'org.webhook.signing_secret',
            scopeLevel: 'company',
            scopeRef: $companyA,
        );

        $transplantationVectors = [
            'different_account' => [$payload, $accountB, 'org.webhook.signing_secret', 'company', $companyA],
            'different_setting_key' => [$payload, $accountA, 'org.smtp.password_secret', 'company', $companyA],
            'different_scope_level' => [$payload, $accountA, 'org.webhook.signing_secret', 'account', $companyA],
            'different_scope_ref' => [$payload, $accountA, 'org.webhook.signing_secret', 'company', $companyB],
            'corrupted_ciphertext' => [
                [
                    'ciphertext' => $payload['ciphertext'] ^ str_repeat("\x01", strlen($payload['ciphertext'])),
                    'nonce' => $payload['nonce'],
                    'key_version' => $payload['key_version'],
                ],
                $accountA,
                'org.webhook.signing_secret',
                'company',
                $companyA,
            ],
            'corrupted_nonce' => [
                [
                    'ciphertext' => $payload['ciphertext'],
                    'nonce' => $payload['nonce'] ^ str_repeat("\xFF", strlen($payload['nonce'])),
                    'key_version' => $payload['key_version'],
                ],
                $accountA,
                'org.webhook.signing_secret',
                'company',
                $companyA,
            ],
        ];

        foreach ($transplantationVectors as $label => [$vecPayload, $vecAcc, $vecKey, $vecLevel, $vecRef]) {
            try {
                $ignored = $cipher->decrypt($vecPayload, $vecAcc, $vecKey, $vecLevel, $vecRef);
                unset($ignored);
                self::fail('Expected DomainProblem settings.secret_auth_failed for vector: '.$label);
            } catch (DomainProblem $problem) {
                self::assertSame('settings.secret_auth_failed', $problem->errorCode, 'Vector failed wrong code: '.$label);
                self::assertStringNotContainsString($secretLiteral, $problem->getMessage());
                self::assertStringNotContainsString($secretLiteral, json_encode($problem->context, JSON_THROW_ON_ERROR));
            }
        }
    }
}
