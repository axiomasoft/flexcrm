<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Templates;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Computes deterministic PostgreSQL 19 `pg_catalog` schema digests canonicalized via
 * RFC 8785 JCS (`S02`), signs them with Ed25519 (`S16`), and persists/verifies
 * `public.tenant_binding` (`ADR-N34`, `S08`).
 */
final readonly class SchemaDigestCalculator
{
    public const string SIGNATURE_DOMAIN = "flexcrm-schema-digest/v1\0";

    /**
     * Introspects `pg_catalog`, canonicalizes via RFC 8785 JCS, computes SHA-256 + Ed25519 signature,
     * and optionally writes the signed digest into `public.tenant_binding`.
     *
     * @param  array{key_id: string, secret_key_base64url: string}  $signingKey
     * @return array{
     *     schema_digest: string,
     *     signature: string,
     *     signing_kid: string,
     *     canonical_jcs: string
     * }
     */
    public function computeAndSign(
        PDO $pdo,
        #[\SensitiveParameter] array $signingKey,
        ?string $resourceRef = null,
        ?int $templateVersion = null,
        bool $writeToBinding = true,
    ): array {
        $snapshot = $this->introspectCatalog($pdo);
        $canonicalJcs = (new JcsCanonicalizer())->canonicalizeValue($snapshot);
        $schemaDigest = hash('sha256', $canonicalJcs);

        $signature = $this->signDigest($schemaDigest, $signingKey['secret_key_base64url']);
        $signingKid = $signingKey['key_id'];
        if (trim($signingKid) === '') {
            throw new InvalidArgumentException('Signing key_id must not be empty.');
        }

        if ($writeToBinding) {
            $this->upsertTemplateBinding($pdo, $schemaDigest, $signature, $signingKid, $resourceRef, $templateVersion);
        }

        return [
            'schema_digest' => $schemaDigest,
            'signature' => $signature,
            'signing_kid' => $signingKid,
            'canonical_jcs' => $canonicalJcs,
        ];
    }

    /**
     * Computes only the deterministic JCS-canonicalized SHA-256 `schema_digest` without signing.
     */
    public function computeDigestHex(PDO $pdo): string
    {
        $snapshot = $this->introspectCatalog($pdo);

        return hash('sha256', (new JcsCanonicalizer())->canonicalizeValue($snapshot));
    }

    /**
     * Verifies an Ed25519 signature over `schema_digest`.
     */
    public function verifySignature(string $schemaDigest, string $signatureBase64Url, string $publicKeyBase64Url): bool
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $schemaDigest) !== 1) {
            return false;
        }
        $sig = self::base64UrlDecode($signatureBase64Url);
        $pub = self::base64UrlDecode($publicKeyBase64Url);
        if ($sig === null || $pub === null
            || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
            || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached(
            $sig,
            self::SIGNATURE_DOMAIN.$schemaDigest,
            $pub,
        );
    }

    /**
     * Post-clone verification on a tenant database `acc_<hex>`: requires a trusted Ed25519
     * public key for `$signingKid`, verifies the signature over `$expectedSchemaDigest`,
     * verifies the live `pg_catalog` digest matches `$expectedSchemaDigest`, and stamps
     * `account:<uuid>` into `public.tenant_binding`.
     *
     * @param  array<string, string>  $trustedPublicKeys  map of `signing_kid => public_key_base64url`
     */
    public function verifyAndBindAccountClone(
        PDO $accountPdo,
        string $accountId,
        string $expectedSchemaDigest,
        int $templateVersion,
        string $signature,
        string $signingKid,
        array $trustedPublicKeys,
    ): void {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $accountId) !== 1) {
            throw new InvalidArgumentException("Invalid account UUID: {$accountId}");
        }
        if ($templateVersion < 1) {
            throw new InvalidArgumentException("Invalid template_version: {$templateVersion}");
        }
        $this->verifySignedDigest($accountPdo, $expectedSchemaDigest, $signature, $signingKid, $trustedPublicKeys);
        $actualDigest = $expectedSchemaDigest;
        $resourceRef = 'account:'.$accountId;
        if ($this->usesRuntimeMarker($accountPdo)) {
            $stmt = $accountPdo->prepare(<<<'SQL'
                UPDATE public.tenant_binding
                   SET resource_ref = ?,
                       incarnation = CASE WHEN account_id IS NULL THEN ? ELSE incarnation END,
                       recovery_generation = CASE WHEN account_id IS NULL THEN ? ELSE recovery_generation END
                 WHERE singleton AND protocol = 'tenant.binding/1' AND owner_id = 'tenant-postgres'
                   AND resource_ref IN (?, ?) AND template_version = ? AND schema_digest = ?
                   AND schema_digest_signature = ? AND signing_kid = ?
                SQL);
            $stmt->execute([$resourceRef, UuidV7::generate(), bin2hex(random_bytes(16)),
                'template:template_flexcrm_v'.$templateVersion, $resourceRef, $templateVersion, $actualDigest, $signature, $signingKid]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('The clone does not carry the signed template binding.');
            }

            return;
        }

        $stmt = $accountPdo->prepare(<<<'SQL'
            INSERT INTO public.tenant_binding (
                binding_id, plane_kind, account_id, incarnation, recovery_generation,
                resource_ref, template_version, schema_digest, schema_digest_signature, signing_kid, updated_at
            )
            VALUES (1, 'tenant_data', ?::uuid, 1, 0, ?, ?, ?, ?, ?, pg_catalog.clock_timestamp())
            ON CONFLICT (binding_id) DO UPDATE SET
                plane_kind = EXCLUDED.plane_kind,
                account_id = EXCLUDED.account_id,
                resource_ref = EXCLUDED.resource_ref,
                template_version = EXCLUDED.template_version,
                schema_digest = EXCLUDED.schema_digest,
                schema_digest_signature = EXCLUDED.schema_digest_signature,
                signing_kid = EXCLUDED.signing_kid,
                updated_at = pg_catalog.clock_timestamp()
            SQL);
        $stmt->execute([$accountId, $resourceRef, $templateVersion, $actualDigest, $signature, $signingKid]);
    }

    /** @param array<string, string> $trustedPublicKeys */
    public function verifySignedDigest(PDO $accountPdo, string $expectedSchemaDigest, string $signature, string $signingKid, array $trustedPublicKeys): void
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $expectedSchemaDigest) !== 1) {
            throw new InvalidArgumentException("Invalid expected schema_digest: {$expectedSchemaDigest}");
        }
        if (trim($signingKid) === '') {
            throw new InvalidArgumentException('Signing key_id (signing_kid) must not be empty.');
        }

        $trustedPublicKey = $trustedPublicKeys[$signingKid] ?? null;
        if (!is_string($trustedPublicKey) || trim($trustedPublicKey) === '') {
            throw new RuntimeException("No trusted Ed25519 public key configured for signing_kid '{$signingKid}'.");
        }
        if (trim($signature) === '' || !$this->verifySignature($expectedSchemaDigest, $signature, $trustedPublicKey)) {
            throw new RuntimeException("Invalid Ed25519 schema_digest signature for signing_kid '{$signingKid}'.");
        }

        $actualDigest = $this->computeDigestHex($accountPdo);
        if (!hash_equals($expectedSchemaDigest, $actualDigest)) {
            throw new RuntimeException(sprintf(
                'Post-clone schema_digest mismatch (expected=%s, actual=%s).',
                $expectedSchemaDigest,
                $actualDigest,
            ));
        }
    }

    /**
     * Introspects 7 deterministic `pg_catalog` surfaces into a canonical associative structure.
     *
     * @return array<string, mixed>
     */
    public function introspectCatalog(PDO $pdo): array
    {
        $sql = <<<'SQL'
            WITH ns AS (
                SELECT oid, nspname
                  FROM pg_catalog.pg_namespace
                 WHERE nspname !~ '^pg_' AND nspname NOT IN ('information_schema', 'ext')
            ), rel AS (
                SELECT c.*, nspname
                  FROM pg_catalog.pg_class c
                  JOIN ns ON ns.oid = c.relnamespace
                 WHERE c.relkind IN ('r', 'p', 'v', 'm', 'S', 'f')
            )
            SELECT surface, entry
              FROM (
                  SELECT 'relation' AS surface,
                         pg_catalog.jsonb_build_array(
                             nspname, relname, relkind, pg_catalog.pg_get_userbyid(relowner),
                             relrowsecurity, relforcerowsecurity, reloptions,
                             pg_catalog.pg_get_expr(relpartbound, oid),
                             CASE WHEN relkind = 'v' THEN pg_catalog.pg_get_viewdef(oid) END,
                             CASE
                                 WHEN relacl IS NULL THEN NULL
                                 ELSE (
                                     SELECT COALESCE(
                                         pg_catalog.array_agg(a::text ORDER BY a::text COLLATE "C"),
                                         ARRAY[]::text[]
                                     )
                                     FROM pg_catalog.unnest(relacl) AS a
                                 )
                             END
                         )::text AS entry
                    FROM rel
                  UNION ALL
                  SELECT 'attribute',
                         pg_catalog.jsonb_build_array(
                             nspname, relname, a.attnum, a.attname,
                             pg_catalog.format_type(a.atttypid, a.atttypmod),
                             a.attnotnull, a.attgenerated, pg_catalog.pg_get_expr(d.adbin, d.adrelid)
                         )::text
                    FROM rel
                    JOIN pg_catalog.pg_attribute a ON a.attrelid = rel.oid
                    LEFT JOIN pg_catalog.pg_attrdef d ON d.adrelid = rel.oid AND d.adnum = a.attnum
                   WHERE a.attnum > 0 AND NOT a.attisdropped
                  UNION ALL
                  SELECT 'constraint',
                         pg_catalog.jsonb_build_array(
                             nspname, relname, c.conname, c.contype, pg_catalog.pg_get_constraintdef(c.oid)
                         )::text
                    FROM rel
                    JOIN pg_catalog.pg_constraint c ON c.conrelid = rel.oid
                  UNION ALL
                  SELECT 'policy',
                         pg_catalog.jsonb_build_array(
                             schemaname, tablename, policyname, permissive, cmd, roles, qual, with_check
                         )::text
                    FROM pg_catalog.pg_policies
                    JOIN ns ON nspname = schemaname
                  UNION ALL
                  SELECT 'index',
                         pg_catalog.jsonb_build_array(
                             nspname, relname, pg_catalog.pg_get_indexdef(i.indexrelid)
                         )::text
                    FROM rel
                    JOIN pg_catalog.pg_index i ON i.indrelid = rel.oid
                  UNION ALL
                  SELECT 'function',
                         pg_catalog.jsonb_build_array(
                             nspname, p.proname, pg_catalog.pg_get_functiondef(p.oid), p.proconfig, p.prosecdef,
                             pg_catalog.pg_get_userbyid(p.proowner),
                             CASE
                                 WHEN p.proacl IS NULL THEN NULL
                                 ELSE (
                                     SELECT COALESCE(
                                         pg_catalog.array_agg(a::text ORDER BY a::text COLLATE "C"),
                                         ARRAY[]::text[]
                                     )
                                     FROM pg_catalog.unnest(p.proacl) AS a
                                 )
                             END
                         )::text
                    FROM ns
                    JOIN pg_catalog.pg_proc p ON p.pronamespace = ns.oid
                   WHERE p.prokind IN ('f', 'p', 'w')
                  UNION ALL
                  SELECT 'trigger',
                         pg_catalog.jsonb_build_array(
                             nspname, relname, pg_catalog.pg_get_triggerdef(t.oid)
                         )::text
                    FROM rel
                    JOIN pg_catalog.pg_trigger t ON t.tgrelid = rel.oid
                   WHERE NOT t.tgisinternal
              ) s
             ORDER BY surface COLLATE "C", entry COLLATE "C"
            SQL;

        $savedSettings = $this->readSessionDeparsingSettings($pdo);
        $this->pinSessionDeparsingSettings($pdo);
        try {
            $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $this->restoreSessionDeparsingSettings($pdo, $savedSettings);
        }
        $grouped = [
            'attribute' => [],
            'constraint' => [],
            'function' => [],
            'index' => [],
            'policy' => [],
            'relation' => [],
            'trigger' => [],
        ];

        foreach ($rows as $row) {
            $surface = (string) $row['surface'];
            $grouped[$surface][] = json_decode((string) $row['entry'], true, 512, JSON_THROW_ON_ERROR);
        }

        return [
            'digest_version' => 1,
            'pg_major' => 19,
            'surfaces' => $grouped,
        ];
    }

    /**
     * @return array{search_path: string, timezone: string}|null
     */
    private function readSessionDeparsingSettings(PDO $pdo): ?array
    {
        $stmt = $pdo->query(
            "SELECT pg_catalog.current_setting('search_path', true) AS search_path, pg_catalog.current_setting('TimeZone', true) AS timezone",
        );
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $first = $rows[0] ?? null;
        if (!is_array($first) || !array_key_exists('search_path', $first) || !array_key_exists('timezone', $first)) {
            return null;
        }

        return [
            'search_path' => (string) $first['search_path'],
            'timezone' => (string) $first['timezone'],
        ];
    }

    private function pinSessionDeparsingSettings(PDO $pdo): void
    {
        $stmt = $pdo->query(
            "SELECT pg_catalog.set_config('search_path', 'pg_catalog', false), pg_catalog.set_config('TimeZone', 'UTC', false)",
        );
        if ($stmt !== false) {
            $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    /**
     * @param  array{search_path: string, timezone: string}|null  $saved
     */
    private function restoreSessionDeparsingSettings(PDO $pdo, ?array $saved): void
    {
        if ($saved === null) {
            return;
        }

        $stmt = $pdo->prepare(
            "SELECT pg_catalog.set_config('search_path', ?, false), pg_catalog.set_config('TimeZone', ?, false)",
        );
        if ($stmt !== false) {
            $stmt->execute([$saved['search_path'], $saved['timezone']]);
            $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    private function signDigest(string $schemaDigest, #[\SensitiveParameter] string $secretKeyBase64Url): string
    {
        $secret = self::base64UrlDecode($secretKeyBase64Url);
        if ($secret === null || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            if (is_string($secret)) {
                sodium_memzero($secret);
            }
            throw new InvalidArgumentException('Invalid Ed25519 secret key for schema digest signing.');
        }

        try {
            $rawSig = sodium_crypto_sign_detached(self::SIGNATURE_DOMAIN.$schemaDigest, $secret);
        } finally {
            sodium_memzero($secret);
        }

        return rtrim(strtr(base64_encode($rawSig), '+/', '-_'), '=');
    }

    private function upsertTemplateBinding(
        PDO $pdo,
        string $schemaDigest,
        string $signature,
        string $signingKid,
        ?string $resourceRef,
        ?int $templateVersion,
    ): void {
        if ($resourceRef === null || $templateVersion === null) {
            return;
        }
        if (preg_match('/\Atemplate:template_flexcrm_v[0-9]+\z/', $resourceRef) !== 1) {
            throw new InvalidArgumentException("Invalid template resource_ref: {$resourceRef}");
        }

        if ($this->usesRuntimeMarker($pdo)) {
            $stmt = $pdo->prepare(<<<'SQL'
                UPDATE public.tenant_binding
                   SET template_version = ?, schema_digest = ?, schema_digest_signature = ?, signing_kid = ?
                 WHERE singleton AND protocol = 'tenant.binding/1' AND owner_id = 'tenant-postgres'
                   AND resource_ref = ? AND plane_kind = 'tenant_template'
                SQL);
            $stmt->execute([$templateVersion, $schemaDigest, $signature, $signingKid, $resourceRef]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('The signing target does not carry the expected template binding.');
            }

            return;
        }

        $stmt = $pdo->prepare(<<<'SQL'
            INSERT INTO public.tenant_binding (
                binding_id, plane_kind, account_id, incarnation, recovery_generation,
                resource_ref, template_version, schema_digest, schema_digest_signature, signing_kid, updated_at
            )
            VALUES (1, 'tenant_template', NULL, 1, 0, ?, ?, ?, ?, ?, pg_catalog.clock_timestamp())
            ON CONFLICT (binding_id) DO UPDATE SET
                plane_kind = 'tenant_template',
                account_id = NULL,
                resource_ref = EXCLUDED.resource_ref,
                template_version = EXCLUDED.template_version,
                schema_digest = EXCLUDED.schema_digest,
                schema_digest_signature = EXCLUDED.schema_digest_signature,
                signing_kid = EXCLUDED.signing_kid,
                updated_at = pg_catalog.clock_timestamp()
            SQL);
        $stmt->execute([$resourceRef, $templateVersion, $schemaDigest, $signature, $signingKid]);
    }

    private function usesRuntimeMarker(PDO $pdo): bool
    {
        $columns = $pdo->query(<<<'SQL'
            SELECT attname FROM pg_catalog.pg_attribute
             WHERE attrelid = 'public.tenant_binding'::regclass AND attname = 'singleton' AND NOT attisdropped
            SQL)->fetchAll(PDO::FETCH_COLUMN);

        return $columns === ['singleton'];
    }

    private static function base64UrlDecode(string $encoded): ?string
    {
        $padded = strtr($encoded, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem > 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }
        $decoded = base64_decode($padded, strict: true);

        return is_string($decoded) ? $decoded : null;
    }
}
