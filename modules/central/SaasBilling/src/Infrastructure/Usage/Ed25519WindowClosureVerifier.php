<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Usage;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\SaasBilling\Domain\WindowClosureAttestation;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

final readonly class Ed25519WindowClosureVerifier
{
    public function __construct(private DatabaseManager $databases, private JcsCanonicalizer $jcs) {}

    /** @param array{payload_jcs: string, signature_ed25519: string} $envelope */
    public function verify(array $envelope): WindowClosureAttestation
    {
        $payload = $envelope['payload_jcs'] ?? null;
        $signature = $envelope['signature_ed25519'] ?? null;
        if (count($envelope) !== 2 || !is_string($payload) || !is_string($signature)
            || strlen($payload) > 8192 || preg_match('/\A[0-9a-f]{128}\z/', $signature) !== 1
            || $this->jcs->canonicalize($payload, zeroFloat: true) !== $payload) {
            throw new InvalidArgumentException('Invalid canonical Ed25519 window closure.');
        }
        $claims = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($claims)) {
            throw new InvalidArgumentException('Invalid canonical Ed25519 window closure.');
        }
        $attestation = new WindowClosureAttestation($claims);
        $publicKey = $this->databases->connection('central')->table('entitlements.cp_signing_keys')->useWritePdo()
            ->where('key_id', $claims['key_id'])->where('purpose', 'billable_feed')
            ->whereIn('status', ['active', 'verify_only'])->whereRaw('activated_at <= pg_catalog.now()')
            ->value('public_key_hex');
        if (!is_string($publicKey) || !$this->verifies($payload, $signature, $publicKey)) {
            throw new InvalidArgumentException('Unverifiable billable window signature.');
        }
        if ($attestation->proofField === 'empty_window_proof_digest') {
            $unsignedProof = $claims;
            unset($unsignedProof['key_id'], $unsignedProof['empty_window_proof_digest']);
            $canonical = $this->jcs->canonicalize(json_encode($unsignedProof, JSON_THROW_ON_ERROR), zeroFloat: true);
            if (!hash_equals($claims['empty_window_proof_digest'], hash('sha256', "tariffler:empty-window:v1\0".$canonical))) {
                throw new InvalidArgumentException('The signed empty proof does not commit to the sealed range.');
            }
        }

        return $attestation;
    }

    public function verifies(string $payload, string $signature, string $publicKey): bool
    {
        return preg_match('/\A[0-9a-f]{128}\z/', $signature) === 1
            && preg_match('/\A[0-9a-f]{64}\z/', $publicKey) === 1
            && sodium_crypto_sign_verify_detached(hex2bin($signature), $payload, hex2bin($publicKey));
    }
}
