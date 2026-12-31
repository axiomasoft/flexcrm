<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Platform;

use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Ed25519 signature verification, RFC 8785 JCS canonicalization, trust profile enforcement,
 * safe path validation, and atomic publishing helpers for signed FlexCMS `platform-dist` bundles.
 */
final class PlatformDistCrypto
{
    public const string SIGNATURE_DOMAIN_PREFIX = "flexcms.platform-dist.v1\0";

    public const string SIGNATURE_DOMAIN_PREFIX_DISPLAY = 'flexcms.platform-dist.v1\0';

    public const string MANIFEST_FORMAT = 'flexcms.platform-dist-manifest.v1';

    public const string SIGNATURE_FORMAT = 'flexcms.platform-dist-signature.v1';

    public const string KEYRING_FORMAT = 'flexcms.platform-trust-keyring.v1';

    public const string LOCK_FORMAT = 'flexcrm.platform-lock.v1';

    public const string CANONICALIZATION = 'rfc8785-jcs';

    public const string ALGORITHM = 'ed25519';

    private const string SPKI_ED25519_PREFIX = "\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00";

    public static function parseEd25519PublicKey(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new RuntimeException('Public key must be non-empty.');
        }

        if (str_contains($trimmed, '-----BEGIN PUBLIC KEY-----')) {
            $pattern = '/-----BEGIN PUBLIC KEY-----(.*?)-----END PUBLIC KEY-----/s';
            if (preg_match($pattern, $trimmed, $matches) !== 1) {
                throw new RuntimeException('Malformed PUBLIC KEY PEM block.');
            }
            $body = (string) preg_replace('/\s+/', '', $matches[1]);
            $der = base64_decode($body, true);
            if ($der === false || strlen($der) !== 44 || !str_starts_with($der, self::SPKI_ED25519_PREFIX)) {
                throw new RuntimeException('Unsupported SPKI Ed25519 public key encoding.');
            }

            return substr($der, 12, 32);
        }

        $decoded = base64_decode($trimmed, true);
        if ($decoded === false || base64_encode($decoded) !== $trimmed) {
            throw new RuntimeException('Public key must be canonical base64 or SPKI PEM.');
        }

        if (strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return $decoded;
        }

        if (strlen($decoded) === 44 && str_starts_with($decoded, self::SPKI_ED25519_PREFIX)) {
            return substr($decoded, 12, 32);
        }

        throw new RuntimeException('Invalid Ed25519 public key length.');
    }

    /**
     * @return array{
     *     format: string,
     *     keys: array<string, array{
     *         key_id: string,
     *         profile: string,
     *         algorithm: string,
     *         pubkey: string,
     *         raw_pubkey: string,
     *         not_before: DateTimeImmutable,
     *         not_after: DateTimeImmutable,
     *         revoked: bool
     *     }>
     * }
     */
    public static function loadKeyring(string $keyringPath): array
    {
        if (!is_file($keyringPath) || is_link($keyringPath)) {
            throw new RuntimeException("Trust keyring missing or symlinked: {$keyringPath}");
        }
        $raw = file_get_contents($keyringPath);
        if ($raw === false) {
            throw new RuntimeException("Unable to read trust keyring: {$keyringPath}");
        }
        $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Trust keyring must be a JSON object.');
        }
        if (($decoded['format'] ?? null) !== self::KEYRING_FORMAT) {
            throw new RuntimeException('Unsupported trust keyring format.');
        }
        $rawKeys = $decoded['keys'] ?? null;
        if (!is_array($rawKeys) || $rawKeys === []) {
            throw new RuntimeException('Trust keyring contains no keys.');
        }

        $keys = [];
        foreach ($rawKeys as $entry) {
            if (!is_array($entry)) {
                throw new RuntimeException('Invalid key entry in trust keyring.');
            }
            $keyId = self::requireString($entry['key_id'] ?? null, 'keys[].key_id');
            if (isset($keys[$keyId])) {
                throw new RuntimeException("Duplicate key_id in trust keyring: {$keyId}");
            }
            $profile = self::requireString($entry['profile'] ?? null, "keys[{$keyId}].profile");
            if (!in_array($profile, ['prod', 'pipeline', 'dev'], true)) {
                throw new RuntimeException("Invalid profile '{$profile}' for key '{$keyId}'.");
            }
            $algorithm = self::requireString($entry['algorithm'] ?? null, "keys[{$keyId}].algorithm");
            if ($algorithm !== self::ALGORITHM) {
                throw new RuntimeException("Unsupported algorithm '{$algorithm}' for key '{$keyId}'.");
            }
            $pubkey = self::requireString($entry['pubkey'] ?? null, "keys[{$keyId}].pubkey");
            $rawPub = self::parseEd25519PublicKey($pubkey);
            $notBefore = self::parseUtcTimestamp(
                self::requireString($entry['not_before'] ?? null, "keys[{$keyId}].not_before"),
                "keys[{$keyId}].not_before",
            );
            $notAfter = self::parseUtcTimestamp(
                self::requireString($entry['not_after'] ?? null, "keys[{$keyId}].not_after"),
                "keys[{$keyId}].not_after",
            );
            $revoked = $entry['revoked'] ?? null;
            if (!is_bool($revoked)) {
                throw new RuntimeException("Field keys[{$keyId}].revoked must be boolean.");
            }
            if ($notAfter < $notBefore) {
                throw new RuntimeException("Invalid validity window for key '{$keyId}'.");
            }

            $keys[$keyId] = [
                'key_id' => $keyId,
                'profile' => $profile,
                'algorithm' => $algorithm,
                'pubkey' => base64_encode($rawPub),
                'raw_pubkey' => $rawPub,
                'not_before' => $notBefore,
                'not_after' => $notAfter,
                'revoked' => $revoked,
            ];
        }

        return [
            'format' => self::KEYRING_FORMAT,
            'keys' => $keys,
        ];
    }

    /**
     * @param array{
     *     key_id: string,
     *     profile: string,
     *     algorithm: string,
     *     pubkey: string,
     *     raw_pubkey: string,
     *     not_before: DateTimeImmutable,
     *     not_after: DateTimeImmutable,
     *     revoked: bool
     * } $key
     */
    public static function assertKeyAllowedForProfile(array $key, string $profile, DateTimeImmutable $now): void
    {
        if (!in_array($profile, ['prod', 'pipeline', 'dev'], true)) {
            throw new RuntimeException("Unsupported verification profile: {$profile}");
        }

        $keyId = $key['key_id'];
        if ($key['revoked']) {
            throw new RuntimeException("Signing key '{$keyId}' is revoked.");
        }
        if ($now < $key['not_before']) {
            throw new RuntimeException("Signing key '{$keyId}' is not yet valid.");
        }
        if ($now > $key['not_after']) {
            throw new RuntimeException("Signing key '{$keyId}' has expired.");
        }

        if ($profile === 'prod') {
            if (!str_starts_with($keyId, 'prod-') || $key['profile'] !== 'prod') {
                throw new RuntimeException("Key '{$keyId}' (profile={$key['profile']}) is forbidden under --profile=prod.");
            }

            return;
        }

        if ($profile === 'pipeline') {
            $allowedPrefix = str_starts_with($keyId, 'prod-') || str_starts_with($keyId, 'pipeline-');
            if (!$allowedPrefix || !in_array($key['profile'], ['prod', 'pipeline'], true)) {
                throw new RuntimeException("Key '{$keyId}' (profile={$key['profile']}) is forbidden under --profile=pipeline.");
            }

            return;
        }

        $devAllowedPrefix = str_starts_with($keyId, 'prod-') || str_starts_with($keyId, 'pipeline-') || str_starts_with($keyId, 'dev-');
        if (!$devAllowedPrefix) {
            throw new RuntimeException("Key '{$keyId}' has invalid key_id prefix for profile '{$profile}'.");
        }
    }

    public static function signingPayload(string $target, string $jcsSha256): string
    {
        return self::SIGNATURE_DOMAIN_PREFIX . $target . "\0" . $jcsSha256;
    }

    public static function jcsSha256(string $rawJson): string
    {
        $canonical = (new JcsCanonicalizer())->canonicalize($rawJson);

        return hash('sha256', $canonical);
    }

    /**
     * @return array{
     *     format: string,
     *     algorithm: string,
     *     canonicalization: string,
     *     domain_prefix: string,
     *     target: string,
     *     key_id: string,
     *     file_sha256: string,
     *     jcs_sha256: string,
     *     signature: string
     * }
     */
    public static function signJsonFile(string $target, string $rawBytes, string $keyId, string $secretKey): array
    {
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('Invalid Ed25519 secret key length.');
        }

        $jcsSha256 = self::jcsSha256($rawBytes);
        $message = self::signingPayload($target, $jcsSha256);
        $signature = sodium_crypto_sign_detached($message, $secretKey);

        return [
            'format' => self::SIGNATURE_FORMAT,
            'algorithm' => self::ALGORITHM,
            'canonicalization' => self::CANONICALIZATION,
            'domain_prefix' => self::SIGNATURE_DOMAIN_PREFIX_DISPLAY,
            'target' => $target,
            'key_id' => $keyId,
            'file_sha256' => hash('sha256', $rawBytes),
            'jcs_sha256' => $jcsSha256,
            'signature' => base64_encode($signature),
        ];
    }

    /**
     * @param array<string, mixed> $envelope
     * @param array{
     *     format: string,
     *     keys: array<string, array{
     *         key_id: string,
     *         profile: string,
     *         algorithm: string,
     *         pubkey: string,
     *         raw_pubkey: string,
     *         not_before: DateTimeImmutable,
     *         not_after: DateTimeImmutable,
     *         revoked: bool
     *     }>
     * } $keyring
     */
    public static function verifyJsonSignature(
        string $target,
        string $rawBytes,
        array $envelope,
        array $keyring,
        string $profile,
        DateTimeImmutable $now,
    ): string {
        if (($envelope['format'] ?? null) !== self::SIGNATURE_FORMAT) {
            throw new RuntimeException("Invalid signature envelope format for '{$target}'.");
        }
        if (($envelope['algorithm'] ?? null) !== self::ALGORITHM) {
            throw new RuntimeException("Unsupported signature algorithm for '{$target}'.");
        }
        if (($envelope['canonicalization'] ?? null) !== self::CANONICALIZATION) {
            throw new RuntimeException("Unsupported canonicalization in signature for '{$target}'.");
        }
        if (($envelope['domain_prefix'] ?? null) !== self::SIGNATURE_DOMAIN_PREFIX_DISPLAY) {
            throw new RuntimeException("Invalid signature domain_prefix for '{$target}'.");
        }
        if (($envelope['target'] ?? null) !== $target) {
            throw new RuntimeException("Signature target mismatch: expected '{$target}'.");
        }

        $keyId = self::requireString($envelope['key_id'] ?? null, "{$target}.sig.key_id");
        $key = $keyring['keys'][$keyId] ?? null;
        if ($key === null) {
            throw new RuntimeException("Unknown signing key_id '{$keyId}' for '{$target}'.");
        }
        self::assertKeyAllowedForProfile($key, $profile, $now);

        $declaredFileSha = self::requireString($envelope['file_sha256'] ?? null, "{$target}.sig.file_sha256");
        $actualFileSha = hash('sha256', $rawBytes);
        if (!hash_equals($declaredFileSha, $actualFileSha)) {
            throw new RuntimeException("File SHA-256 mismatch for '{$target}'.");
        }

        $declaredJcsSha = self::requireString($envelope['jcs_sha256'] ?? null, "{$target}.sig.jcs_sha256");
        $actualJcsSha = self::jcsSha256($rawBytes);
        if (!hash_equals($declaredJcsSha, $actualJcsSha)) {
            throw new RuntimeException("RFC 8785 JCS SHA-256 mismatch for '{$target}'.");
        }

        $sigB64 = self::requireString($envelope['signature'] ?? null, "{$target}.sig.signature");
        $sigBytes = base64_decode($sigB64, true);
        if ($sigBytes === false || base64_encode($sigBytes) !== $sigB64 || strlen($sigBytes) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException("Invalid Ed25519 signature bytes for '{$target}'.");
        }

        $message = self::signingPayload($target, $actualJcsSha);
        if ($key['raw_pubkey'] === '' || !sodium_crypto_sign_verify_detached($sigBytes, $message, $key['raw_pubkey'])) {
            throw new RuntimeException("Ed25519 signature verification failed for '{$target}'.");
        }

        return $keyId;
    }

    public static function isValidSemver(string $version): bool
    {
        return preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/', $version) === 1;
    }

    public static function parseUtcTimestamp(string $value, string $field): DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value) !== 1) {
            throw new RuntimeException("Field {$field} must be RFC3339 UTC (YYYY-MM-DDTHH:MM:SSZ).");
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
        if ($dt === false || $dt->format('Y-m-d\TH:i:s\Z') !== $value) {
            throw new RuntimeException("Field {$field} is not a valid calendar UTC timestamp.");
        }

        return $dt;
    }

    public static function assertSafeRelativePath(string $path, string $label): void
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new RuntimeException("Invalid {$label}: empty or NUL byte.");
        }
        if (str_starts_with($path, '/') || str_starts_with($path, '\\')) {
            throw new RuntimeException("Absolute path rejected in {$label}: '{$path}'.");
        }
        $normalized = str_replace('\\', '/', $path);
        foreach (explode('/', $normalized) as $part) {
            if ($part === '..') {
                throw new RuntimeException("Path traversal (..) rejected in {$label}: '{$path}'.");
            }
        }
    }

    public static function assertNoSymlinkPath(string $path, string $allowedRoot, string $label): void
    {
        $realRoot = realpath($allowedRoot);
        if ($realRoot === false) {
            throw new RuntimeException("Cannot resolve allowed root: {$allowedRoot}");
        }

        $normalizedPath = str_replace('\\', '/', $path);
        $normalizedRoot = rtrim(str_replace('\\', '/', $allowedRoot), '/');
        if (str_starts_with($normalizedPath, $normalizedRoot . '/')) {
            $rel = substr($normalizedPath, strlen($normalizedRoot) + 1);
            $cur = $realRoot;
            foreach (explode('/', $rel) as $comp) {
                if ($comp === '' || $comp === '.') {
                    continue;
                }
                if ($comp === '..') {
                    throw new RuntimeException("Path traversal (..) rejected in {$label}: '{$path}'.");
                }
                $cur .= '/' . $comp;
                if (is_link($cur)) {
                    throw new RuntimeException("Symlink rejected at {$cur} ({$label}).");
                }
            }
        }

        if (is_link($path)) {
            throw new RuntimeException("Symlink rejected at {$path} ({$label}).");
        }
        if (file_exists($path)) {
            $realPath = realpath($path);
            if ($realPath === false) {
                throw new RuntimeException("Unresolvable path at {$path} ({$label}).");
            }
            if ($realPath !== $realRoot && !str_starts_with($realPath, $realRoot . '/')) {
                throw new RuntimeException("Path escape outside {$realRoot} detected: {$path} -> {$realPath} ({$label}).");
            }
        }
    }

    public static function atomicWriteFile(string $targetPath, string $contents): void
    {
        $dir = dirname($targetPath);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException("Unable to create directory: {$dir}");
        }
        if (is_link($targetPath)) {
            throw new RuntimeException("Refusing to write through symlink: {$targetPath}");
        }
        $tmpPath = $dir . '/.' . basename($targetPath) . '.tmp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmpPath, $contents) !== strlen($contents)) {
            if (is_file($tmpPath)) {
                unlink($tmpPath);
            }
            throw new RuntimeException("Failed writing temp file: {$tmpPath}");
        }
        chmod($tmpPath, 0644);
        if (!rename($tmpPath, $targetPath)) {
            unlink($tmpPath);
            throw new RuntimeException("Failed atomic rename into: {$targetPath}");
        }
    }

    public static function atomicReplaceDir(string $stagingDir, string $targetDir): void
    {
        $parentDir = dirname($targetDir);
        if (!is_dir($parentDir) && !mkdir($parentDir, 0755, true) && !is_dir($parentDir)) {
            throw new RuntimeException("Unable to create parent directory: {$parentDir}");
        }
        if (is_link($targetDir)) {
            throw new RuntimeException("Refusing to replace symlink target directory: {$targetDir}");
        }

        $backupDir = null;
        if (is_dir($targetDir)) {
            $backupDir = $parentDir . '/.' . basename($targetDir) . '.bak-' . getmypid() . '-' . bin2hex(random_bytes(4));
            if (!rename($targetDir, $backupDir)) {
                throw new RuntimeException("Failed moving existing directory aside: {$targetDir}");
            }
        }

        if (!rename($stagingDir, $targetDir)) {
            if ($backupDir !== null && is_dir($backupDir)) {
                rename($backupDir, $targetDir);
            }
            throw new RuntimeException("Failed atomic directory publish to: {$targetDir}");
        }

        if ($backupDir !== null && is_dir($backupDir)) {
            self::removeDir($backupDir);
        }
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir) && !is_link($dir)) {
            return;
        }
        if (is_link($dir)) {
            unlink($dir);

            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isDir() && !$item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }

    private static function requireString(mixed $value, string $label): string
    {
        if (!is_string($value) || $value === '') {
            throw new RuntimeException("Expected non-empty string for {$label}.");
        }

        return $value;
    }
}
