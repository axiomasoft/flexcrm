<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\Repositories;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\McpHub\Contracts\McpToolContributor;
use RuntimeException;
use stdClass;

final readonly class PublishedToolCatalog implements McpToolContributor
{
    /**
     * Authoritative Ed25519 keyring (base64 public keys) for AOT-signed v2 `mcp-tools.json` catalogs.
     *
     * @var array<string, string>
     */
    public const array DEFAULT_TRUSTED_KEYRING = [
        'flexcrm-aot-v1' => 'V/JWW16NQ4d+TOXrVqrsSqI+JwXUgfKHo9FvFIL3EMQ=',
    ];

    /**
     * @param array<string, string> $trustedKeyring
     */
    public function __construct(
        private string $path,
        private JcsCanonicalizer $jcs,
        private array $trustedKeyring = self::DEFAULT_TRUSTED_KEYRING,
    ) {}

    /** @return list<stdClass> */
    public function descriptors(): iterable
    {
        $source = is_readable($this->path) ? file_get_contents($this->path) : false;
        if ($source === false) {
            throw new RuntimeException('Published MCP catalog unavailable.');
        }
        $this->jcs->canonicalize($source, zeroFloat: true);
        $decoded = json_decode($source, flags: JSON_THROW_ON_ERROR);
        if (!$decoded instanceof stdClass) {
            throw new RuntimeException('Published MCP catalog must be a signed v2 JSON object.');
        }
        $this->verifyV2CatalogEnvelope($decoded);
        $tools = $decoded->tools ?? null;

        if (!is_array($tools) || $tools === []) {
            throw new RuntimeException('Published MCP catalog is empty or invalid.');
        }
        $validated = [];
        foreach ($tools as $tool) {
            if (!$tool instanceof stdClass) {
                throw new RuntimeException('Published MCP tool descriptor is invalid.');
            }
            $validated[] = $tool;
        }

        return $validated;
    }

    private function verifyV2CatalogEnvelope(stdClass $catalog): void
    {
        if (($catalog->schema_version ?? null) !== 2) {
            throw new RuntimeException('Unsupported published MCP catalog schema version.');
        }
        $keyId = $catalog->ed25519_key_id ?? null;
        $publicKeyB64 = $catalog->ed25519_public_key ?? null;
        $signatureB64 = $catalog->ed25519_signature ?? null;
        if (!is_string($keyId) || $keyId === '' || !is_string($publicKeyB64) || $publicKeyB64 === '' || !is_string($signatureB64) || $signatureB64 === '') {
            throw new RuntimeException('Published v2 MCP catalog is missing Ed25519 signature metadata.');
        }

        $pinnedPublicKeyB64 = $this->trustedKeyring[$keyId] ?? null;
        if (!is_string($pinnedPublicKeyB64) || $pinnedPublicKeyB64 === '' || !hash_equals($pinnedPublicKeyB64, $publicKeyB64)) {
            throw new RuntimeException(sprintf('Published v2 MCP catalog Ed25519 key "%s" is untrusted.', $keyId));
        }

        $publicKey = base64_decode($publicKeyB64, true);
        $signature = base64_decode($signatureB64, true);
        if (!is_string($publicKey) || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || !is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException('Published v2 MCP catalog Ed25519 signature encoding is invalid.');
        }

        $unsigned = clone $catalog;
        unset($unsigned->ed25519_signature);
        $canonicalUnsigned = $this->jcs->canonicalize(
            json_encode($unsigned, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            zeroFloat: true,
        );
        if (!sodium_crypto_sign_verify_detached($signature, $canonicalUnsigned, $publicKey)) {
            throw new RuntimeException('Published v2 MCP catalog Ed25519 signature verification failed.');
        }
    }
}
