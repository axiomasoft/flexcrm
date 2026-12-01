<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks\Ports;

interface WebhookSecretCipher
{
    public function encrypt(string $secret, string $account, string $company, string $subscription): string;

    public function decrypt(string $ciphertext, string $account, string $company, string $subscription): string;
}
