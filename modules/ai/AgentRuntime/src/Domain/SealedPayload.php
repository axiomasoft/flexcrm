<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain;

use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;

final readonly class SealedPayload
{
    public function __construct(
        #[\SensitiveParameter] public string $ciphertext,
        public string $nonce,
        public string $tag,
        public int $version,
    ) {}

    public function encode(): string
    {
        return $this->version.':'.base64_encode($this->nonce.$this->tag.$this->ciphertext);
    }

    public static function decode(#[\SensitiveParameter] string $encoded): self
    {
        [$version, $value] = array_pad(explode(':', $encoded, 2), 2, '');
        $bytes = base64_decode($value, true);
        if (!ctype_digit($version) || (int) $version < 1 || $bytes === false || strlen($bytes) < 28) {
            throw new RuntimeFailure(503, 'encrypted_payload_invalid');
        }

        return new self(substr($bytes, 28), substr($bytes, 0, 12), substr($bytes, 12, 16), (int) $version);
    }
}
