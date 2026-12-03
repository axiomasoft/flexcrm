<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Contracts;

interface PiiCipherPort
{
    public function encrypt(string $plaintext, string $orderId, string $sellerRef): string;

    public function decrypt(string $ciphertext, string $orderId, string $sellerRef): string;

    public function blindIndex(string $field, string $value): string;
}
