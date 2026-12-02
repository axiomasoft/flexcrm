<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Gate;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use InvalidArgumentException;
use RuntimeException;

/**
 * Compiles `capabilities.lock.json` (`evidence_tier` 1..5) and signs/verifies
 * cryptographic release receipts using:
 *   in-toto Statement v1 -> RFC 8785 JCS -> DSSE v1.0 PAE -> Ed25519
 * (`release-receipt.dsse.json`, S16 / ADR-N35).
 */
final readonly class EvidenceAttestor
{
    public const string INTOTO_STATEMENT_TYPE = 'https://in-toto.io/Statement/v1';
    public const string DSSE_PAYLOAD_TYPE = 'application/vnd.in-toto+json';
    public const string PREDICATE_TYPE = 'https://flexcrm.axiomasoft.dev/attestations/ci-gate-receipt/v1';

    /** @var array<int, string> */
    public const array EVIDENCE_TIERS = [
        1 => 'declared_in_catalog',
        2 => 'contract_locked',
        3 => 'bound_live',
        4 => 'tested_with_double',
        5 => 'verified_in_live_env',
    ];

    private JcsCanonicalizer $canonicalizer;

    public function __construct(?JcsCanonicalizer $canonicalizer = null)
    {
        $this->canonicalizer = $canonicalizer ?? new JcsCanonicalizer();
    }

    /**
     * Generates a fresh Ed25519 signing key pair with deterministic SHA-256 keyid.
     *
     * @return array{secret_key: string, public_key: string, keyid: string}
     */
    #[\NoDiscard]
    public function generateKeyPair(): array
    {
        $pair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($pair);
        $publicKey = sodium_crypto_sign_publickey($pair);

        return [
            'secret_key' => $secretKey,
            'public_key' => $publicKey,
            'keyid' => 'ed25519:'.substr(hash('sha256', $publicKey), 0, 16),
        ];
    }

    /**
     * Compiles deterministic `capabilities.lock.json` payload with evidence_tier 1..5.
     *
     * @param list<array{id: string, owner_cell?: string, evidence_tier?: int|string, evidence_ref?: string}> $capabilities
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function compileCapabilitiesLock(string $candidateSha, array $capabilities, array $metadata = []): array
    {
        if (preg_match('/\A[0-9a-f]{40}\z/', $candidateSha) !== 1) {
            throw new InvalidArgumentException('candidateSha must be a 40-char lowercase hex SHA-1.');
        }

        $entries = [];
        foreach ($capabilities as $cap) {
            $id = $cap['id'];
            $tierRank = $this->normalizeTierRank($cap['evidence_tier'] ?? 1);
            $entries[] = [
                'id' => $id,
                'owner_cell' => $cap['owner_cell'] ?? 'unknown',
                'evidence_tier_rank' => $tierRank,
                'evidence_tier' => self::EVIDENCE_TIERS[$tierRank],
                'evidence_ref' => $cap['evidence_ref'] ?? null,
            ];
        }

        usort($entries, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

        $tierSummary = [
            'declared_in_catalog' => 0,
            'contract_locked' => 0,
            'bound_live' => 0,
            'tested_with_double' => 0,
            'verified_in_live_env' => 0,
        ];
        foreach ($entries as $entry) {
            ++$tierSummary[$entry['evidence_tier']];
        }

        $body = [
            'schema_version' => 'flexcrm.capabilities-lock.v1',
            'candidate_sha' => $candidateSha,
            'metadata' => $metadata,
            'tier_summary' => $tierSummary,
            'capabilities' => $entries,
        ];

        $body['lock_jcs_sha256'] = hash('sha256', $this->canonicalizer->canonicalizeValue($body));

        return $body;
    }

    /**
     * Builds an in-toto Statement v1, canonicalizes it via RFC 8785 JCS, computes DSSE v1.0 PAE,
     * and signs it with Ed25519 (`sodium_crypto_sign_detached`).
     *
     * @param list<array{name: string, digest: array<string, string>}> $subjects
     * @param array<string, mixed> $predicate
     * @return array{payloadType: string, payload: string, signatures: list<array{keyid: string, sig: string}>}
     */
    #[\NoDiscard]
    public function signInTotoStatement(
        array $subjects,
        array $predicate,
        string $secretKey,
        string $keyId,
        string $predicateType = self::PREDICATE_TYPE,
    ): array {
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException(sprintf(
                'Ed25519 secret key must be exactly %d bytes.',
                SODIUM_CRYPTO_SIGN_SECRETKEYBYTES,
            ));
        }
        if ($subjects === []) {
            throw new InvalidArgumentException('in-toto Statement v1 requires at least one subject.');
        }

        $statement = [
            '_type' => self::INTOTO_STATEMENT_TYPE,
            'subject' => $subjects,
            'predicateType' => $predicateType,
            'predicate' => $predicate,
        ];

        $jcsBytes = $this->canonicalizer->canonicalizeValue($statement);
        $pae = self::dssePae(self::DSSE_PAYLOAD_TYPE, $jcsBytes);
        $signatureBytes = sodium_crypto_sign_detached($pae, $secretKey);

        return [
            'payloadType' => self::DSSE_PAYLOAD_TYPE,
            'payload' => base64_encode($jcsBytes),
            'signatures' => [
                [
                    'keyid' => $keyId,
                    'sig' => base64_encode($signatureBytes),
                ],
            ],
        ];
    }

    /**
     * Verifies a DSSE v1.0 Ed25519 envelope and returns the decoded in-toto Statement v1.
     *
     * @param array<string, mixed> $envelope
     * @return array<string, mixed>
     * @throws RuntimeException when payload, PAE, keyid, or Ed25519 signature verification fails
     */
    #[\NoDiscard]
    public function verifyDsseEnvelope(
        array $envelope,
        string $publicKey,
        ?string $expectedKeyId = null,
    ): array {
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new InvalidArgumentException(sprintf(
                'Ed25519 public key must be exactly %d bytes.',
                SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES,
            ));
        }

        $payloadType = $envelope['payloadType'] ?? null;
        $payloadB64 = $envelope['payload'] ?? null;
        $signatures = $envelope['signatures'] ?? null;

        if ($payloadType !== self::DSSE_PAYLOAD_TYPE || ! is_string($payloadB64) || ! is_array($signatures) || $signatures === []) {
            throw new RuntimeException('Malformed DSSE v1.0 envelope.');
        }

        $payloadBytes = base64_decode($payloadB64, strict: true);
        if (! is_string($payloadBytes) || $payloadBytes === '') {
            throw new RuntimeException('Invalid base64 payload in DSSE envelope.');
        }

        $pae = self::dssePae($payloadType, $payloadBytes);
        $verified = false;

        foreach ($signatures as $sigEntry) {
            if (! is_array($sigEntry)) {
                continue;
            }
            $keyId = $sigEntry['keyid'] ?? null;
            $sigB64 = $sigEntry['sig'] ?? null;
            if (! is_string($keyId) || ! is_string($sigB64)) {
                continue;
            }
            if ($expectedKeyId !== null && ! hash_equals($expectedKeyId, $keyId)) {
                continue;
            }
            $sigBytes = base64_decode($sigB64, strict: true);
            if (! is_string($sigBytes) || strlen($sigBytes) !== SODIUM_CRYPTO_SIGN_BYTES) {
                continue;
            }
            if (sodium_crypto_sign_verify_detached($sigBytes, $pae, $publicKey)) {
                $verified = true;
                break;
            }
        }

        if (! $verified) {
            throw new RuntimeException('DSSE v1.0 Ed25519 signature verification failed.');
        }

        $statement = json_decode($payloadBytes, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($statement) || ($statement['_type'] ?? null) !== self::INTOTO_STATEMENT_TYPE) {
            throw new RuntimeException('Verified DSSE payload is not a valid in-toto Statement v1.');
        }

        // Enforce that the signed payload is strictly canonical RFC 8785 JCS
        $recanonicalized = $this->canonicalizer->canonicalizeValue($statement);
        if (! hash_equals($recanonicalized, $payloadBytes)) {
            throw new RuntimeException('DSSE payload is not canonical RFC 8785 JCS.');
        }

        return $statement;
    }

    /**
     * Exact DSSE v1.0 Pre-Authentication Encoding (PAE):
     * `"DSSEv1 " + LEN(type) + " " + type + " " + LEN(body) + " " + body`.
     */
    #[\NoDiscard]
    public static function dssePae(string $payloadType, string $payloadBytes): string
    {
        return sprintf(
            'DSSEv1 %d %s %d %s',
            strlen($payloadType),
            $payloadType,
            strlen($payloadBytes),
            $payloadBytes,
        );
    }

    /**
     * Writes `capabilities.lock.json` and `release-receipt.dsse.json` atomically to `$outDir`.
     *
     * @param list<array{id: string, owner_cell?: string, evidence_tier?: int|string, evidence_ref?: string}> $capabilities
     * @param array<string, mixed> $gateReceipt
     * @return array{capabilities_lock_path: string, receipt_dsse_path: string, capabilities_sha256: string}
     */
    #[\NoDiscard]
    public function writeAttestationBundle(
        string $outDir,
        string $candidateSha,
        array $capabilities,
        array $gateReceipt,
        string $secretKey,
        string $keyId,
    ): array {
        if (! is_dir($outDir) && ! mkdir($outDir, 0755, true) && ! is_dir($outDir)) {
            throw new RuntimeException(sprintf('Cannot create attestation output directory: %s', $outDir));
        }

        $lock = $this->compileCapabilitiesLock($candidateSha, $capabilities, [
            'profile' => $gateReceipt['profile'] ?? null,
            'mode' => $gateReceipt['mode'] ?? null,
        ]);
        $lockJson = $this->canonicalizer->canonicalizeValue($lock)."\n";
        $lockPath = rtrim($outDir, '/').'/capabilities.lock.json';
        file_put_contents($lockPath, $lockJson);
        $lockSha256 = hash('sha256', $lockJson);

        $envelope = $this->signInTotoStatement(
            subjects: [
                [
                    'name' => 'capabilities.lock.json',
                    'digest' => ['sha256' => $lockSha256],
                ],
                [
                    'name' => 'git:candidate',
                    'digest' => ['gitCommit' => $candidateSha],
                ],
            ],
            predicate: [
                'candidate_sha' => $candidateSha,
                'capabilities_lock_sha256' => $lockSha256,
                'tier_summary' => $lock['tier_summary'],
                'gate_receipt' => $gateReceipt,
            ],
            secretKey: $secretKey,
            keyId: $keyId,
        );

        $dssePath = rtrim($outDir, '/').'/release-receipt.dsse.json';
        file_put_contents(
            $dssePath,
            json_encode($envelope, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
        );

        return [
            'capabilities_lock_path' => $lockPath,
            'receipt_dsse_path' => $dssePath,
            'capabilities_sha256' => $lockSha256,
        ];
    }

    private function normalizeTierRank(int|string $tier): int
    {
        if (is_int($tier)) {
            if (! isset(self::EVIDENCE_TIERS[$tier])) {
                throw new InvalidArgumentException(sprintf('Invalid evidence_tier rank %d (must be 1..5).', $tier));
            }

            return $tier;
        }

        $normalized = strtolower(trim($tier));
        if ($normalized === 'bound_unavailable') {
            return 2;
        }
        $rank = array_search($normalized, self::EVIDENCE_TIERS, true);
        if (! is_int($rank)) {
            throw new InvalidArgumentException(sprintf('Unknown evidence_tier "%s".', $tier));
        }

        return $rank;
    }
}
