<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use FlexCrm\Modules\AgentRuntime\Application\Ports\TenantKeys;
use FlexCrm\Modules\AgentRuntime\Contracts\{RuntimeFailure, RuntimePrincipal};
use FlexCrm\Modules\AgentRuntime\Domain\SealedPayload;

final readonly class TenantPayloadCipher
{
    public function __construct(private TenantKeys $keys, private int $version = 1) {}

    public function seal(RuntimePrincipal $scope, string $purpose, string $binding, #[\SensitiveParameter] string $plaintext): SealedPayload
    {
        $nonce = random_bytes(12);
        $tag = '';
        $bytes = openssl_encrypt($plaintext, 'aes-256-gcm', $this->keys->key($scope, $purpose, $this->version),
            OPENSSL_RAW_DATA, $nonce, $tag, $this->aad($scope, $binding, $this->version));
        if ($bytes === false) {
            throw new RuntimeFailure(503, 'encrypted_payload_unavailable');
        }

        return new SealedPayload($bytes, $nonce, $tag, $this->version);
    }

    public function open(RuntimePrincipal $scope, string $purpose, string $binding, SealedPayload $value): string
    {
        $plain = openssl_decrypt($value->ciphertext, 'aes-256-gcm', $this->keys->key($scope, $purpose, $value->version),
            OPENSSL_RAW_DATA, $value->nonce, $value->tag, $this->aad($scope, $binding, $value->version));
        if ($plain === false) {
            throw new RuntimeFailure(503, 'encrypted_payload_invalid');
        }

        return $plain;
    }

    private function aad(RuntimePrincipal $scope, string $binding, int $version): string
    {
        return json_encode([$scope->scope->accountId, $scope->company(), $binding, $version], JSON_THROW_ON_ERROR);
    }
}
