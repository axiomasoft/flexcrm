<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure;

use FlexCrm\Modules\Feed\Application\Ports\PollKeyCipher;
use Illuminate\Encryption\Encrypter;

final readonly class LaravelPollKeyCipher implements PollKeyCipher
{
    public function __construct(private Encrypter $encryption) {}

    public function encrypt(string $key): string
    {
        return $this->encryption->encryptString($key);
    }

    public function decrypt(string $ciphertext): string
    {
        return $this->encryption->decryptString($ciphertext);
    }
}
