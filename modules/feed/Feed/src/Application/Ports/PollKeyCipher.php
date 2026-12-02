<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Ports;

interface PollKeyCipher
{
    public function encrypt(string $key): string;

    public function decrypt(string $ciphertext): string;
}
