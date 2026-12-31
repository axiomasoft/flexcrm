<?php

declare(strict_types=1);

namespace FlexCrm\Box\ControlPlane;

use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use PDO;
use RuntimeException;

/**
 * Self-signed Ed25519 verifier and keypair provisioner for ModularBox `public.tenant_binding`.
 * Eliminates any dependency on `axiomasoft/tenant-postgres` or `CREATEDB`.
 */
final readonly class TenantBindingVerifier
{
    public const string SIGNATURE_DOMAIN_PREFIX = "flexcrm.box.tenant_binding.v1\n";

    public function __construct(
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * @return array{secret_key: string, public_key: string, key_id: string}
     */
    public static function generateKeyPair(): array
    {
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);

        return [
            'secret_key' => base64_encode($secret),
            'public_key' => base64_encode($public),
            'key_id' => 'box-ed25519:'.substr(hash('sha256', $public), 0, 16),
        ];
    }

    /**
     * @return array{secret_key: string, public_key: string, key_id: string}
     */
    public static function provisionKeyPairFiles(string $secretKeyPath, string $publicKeyPath): array
    {
        $pair = self::generateKeyPair();

        foreach ([dirname($secretKeyPath), dirname($publicKeyPath)] as $dir) {
            if (! is_dir($dir) && ! mkdir($dir, 0750, true) && ! is_dir($dir)) {
                throw new RuntimeException(sprintf('Unable to create box key directory: %s', $dir));
            }
        }

        if (file_put_contents($secretKeyPath, $pair['secret_key']."\n", LOCK_EX) === false) {
            throw new RuntimeException(sprintf('Unable to write Ed25519 secret key: %s', $secretKeyPath));
        }
        chmod($secretKeyPath, 0600);

        if (file_put_contents($publicKeyPath, $pair['public_key']."\n", LOCK_EX) === false) {
            throw new RuntimeException(sprintf('Unable to write Ed25519 public key: %s', $publicKeyPath));
        }
        chmod($publicKeyPath, 0644);

        return $pair;
    }

    public function canonicalSigningPayload(TenantBindingRecord $record): string
    {
        return self::SIGNATURE_DOMAIN_PREFIX.$this->canonicalizer->canonicalizeValue($record->toSigningArray());
    }

    public function signRecord(TenantBindingRecord $record, string $secretKeyBase64): string
    {
        $secret = base64_decode(trim($secretKeyBase64), true);
        if (! is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('Invalid Ed25519 secret key length for ModularBox tenant_binding signing.');
        }

        $signature = sodium_crypto_sign_detached($this->canonicalSigningPayload($record), $secret);

        return base64_encode($signature);
    }

    public function verifyRecord(TenantBindingRecord $record, string $publicKeyBase64): void
    {
        if ($record->bindingId !== 1) {
            throw new RuntimeException('ModularBox tenant_binding singleton binding_id must equal 1.');
        }
        if ($record->planeKind !== 'tenant_data') {
            throw new RuntimeException(sprintf('ModularBox tenant_binding plane_kind must be "tenant_data", got "%s".', $record->planeKind));
        }
        if ($record->accountId === null || ! UuidV7::isValid($record->accountId)) {
            throw new RuntimeException('ModularBox tenant_binding account_id must be a valid UUIDv7.');
        }
        if ($record->resourceRef !== 'account:'.$record->accountId) {
            throw new RuntimeException('ModularBox tenant_binding resource_ref does not match account_id.');
        }
        if ($record->incarnation < 1) {
            throw new RuntimeException('ModularBox tenant_binding incarnation must be >= 1.');
        }
        if ($record->recoveryGeneration < 0) {
            throw new RuntimeException('ModularBox tenant_binding recovery_generation must be >= 0.');
        }
        if ($record->templateVersion < 1) {
            throw new RuntimeException('ModularBox tenant_binding template_version must be >= 1.');
        }
        if (preg_match('/\A[0-9a-f]{64}\z/', $record->schemaDigest) !== 1) {
            throw new RuntimeException('ModularBox tenant_binding schema_digest must be a 64-char lowercase SHA-256 hex digest.');
        }
        if ($record->signingKid === null || $record->signingKid === '') {
            throw new RuntimeException('ModularBox tenant_binding signing_kid is missing.');
        }
        if ($record->schemaDigestSignature === null || $record->schemaDigestSignature === '') {
            throw new RuntimeException('ModularBox tenant_binding schema_digest_signature is missing.');
        }

        $publicKey = base64_decode(trim($publicKeyBase64), true);
        if (! is_string($publicKey) || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RuntimeException('Invalid Ed25519 public key length for ModularBox tenant_binding verification.');
        }

        $signature = base64_decode(trim($record->schemaDigestSignature), true);
        if (! is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException('Invalid Ed25519 signature encoding in ModularBox tenant_binding.');
        }

        if (! sodium_crypto_sign_verify_detached($signature, $this->canonicalSigningPayload($record), $publicKey)) {
            throw new RuntimeException('ModularBox tenant_binding Ed25519 signature verification failed.');
        }
    }

    public function verifyFromPdo(PDO $pdo, string $publicKeyBase64): TenantBindingRecord
    {
        $stmt = $pdo->query(<<<'SQL'
            SELECT binding_id, plane_kind, account_id, incarnation, recovery_generation,
                   resource_ref, template_version, schema_digest, schema_digest_signature,
                   signing_kid, legal_hold_active
              FROM public.tenant_binding
            SQL);
        if ($stmt === false) {
            throw new RuntimeException('Failed to query public.tenant_binding.');
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            throw new RuntimeException(sprintf('Expected exactly 1 row in public.tenant_binding, found %d.', count($rows)));
        }

        $record = TenantBindingRecord::fromRow($rows[0]);
        $this->verifyRecord($record, $publicKeyBase64);

        return $record;
    }
}
