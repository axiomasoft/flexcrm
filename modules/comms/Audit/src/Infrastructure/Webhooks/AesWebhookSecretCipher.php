<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Webhooks;

use FlexChassis\Runtime\FileSecrets;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookSecretCipher;
use RuntimeException;

final readonly class AesWebhookSecretCipher implements WebhookSecretCipher
{
    public function __construct(private FileSecrets $keys) {}

    public function encrypt(string $secret, string $account, string $company, string $subscription): string
    {
        ['kid' => $kid, 'key' => $key] = $this->keys->key('webhook-keyring.json', 32, maximumBytes: 32);
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($secret, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag,
            $this->aad($account, $company, $subscription, $kid), 16);
        if ($ciphertext === false) {
            throw new RuntimeException('Webhook secret encryption failed.');
        }

        return chr(strlen($kid)).$kid.$nonce.$tag.$ciphertext;
    }

    public function decrypt(string $ciphertext, string $account, string $company, string $subscription): string
    {
        if (strlen($ciphertext) < 62 || ($length = ord($ciphertext[0])) < 1 || strlen($ciphertext) < 61 + $length) {
            throw new RuntimeException('Webhook secret ciphertext is malformed.');
        }
        $kid = substr($ciphertext, 1, $length);
        $bytes = substr($ciphertext, 1 + $length);
        ['key' => $key] = $this->keys->key('webhook-keyring.json', 32, $kid, 32);
        $secret = openssl_decrypt(substr($bytes, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            substr($bytes, 0, 12), substr($bytes, 12, 16), $this->aad($account, $company, $subscription, $kid));
        if ($secret === false) {
            throw new RuntimeException('Webhook secret authentication failed.');
        }

        return $secret;
    }

    private function aad(string $account, string $company, string $subscription, string $kid): string
    {
        return "flexcrm.webhook.v1\0{$account}\0{$company}\0{$subscription}\0{$kid}";
    }
}
