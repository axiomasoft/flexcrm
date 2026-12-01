<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Infrastructure\Ukep;

use FlexCrm\Modules\ExternalEgress\Contracts\UkepSignatureVerifierPort;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;

final readonly class DetachedCadesVerifier implements UkepSignatureVerifierPort
{
    public const MAX_PAYLOAD_BYTES = 1_048_576;
    public const MAX_SIGNATURE_BYTES = 262_144;

    public function __construct(private string $binary) {}

    public function verify(string $payload, string $signature, string $expectedSha256): string
    {
        $digest = hash('sha256', $payload);
        if ($payload === '' || strlen($payload) > self::MAX_PAYLOAD_BYTES || $signature === ''
            || strlen($signature) > self::MAX_SIGNATURE_BYTES || !hash_equals($expectedSha256, $digest)) {
            throw new InvalidArgumentException('The detached signature or payload digest is invalid.');
        }
        if (!str_starts_with($this->binary, '/') || !is_file($this->binary) || !is_executable($this->binary)) {
            throw new RuntimeException('The qualified CAdES verification backend is unavailable.');
        }

        // The deployment backend validates GOST, qualified trust, revocation and CAdES timestamps.
        // It receives only public signature material and the detached content, through stdin.
        $process = new Process([$this->binary, 'verify-detached'], input: json_encode([
            'payload_base64' => base64_encode($payload),
            'signature_base64' => base64_encode($signature),
            'payload_sha256' => $digest,
        ], JSON_THROW_ON_ERROR), timeout: 5);
        if ($process->run() !== 0) {
            throw new InvalidArgumentException('Qualified detached signature verification failed.');
        }
        $result = json_decode($process->getOutput(), true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($result) || ($result['verified'] ?? null) !== true || ($result['detached'] ?? null) !== true
            || ($result['qualified_chain_valid'] ?? null) !== true || ($result['certificate_time_valid'] ?? null) !== true
            || ($result['revocation_checked'] ?? null) !== true
            || (($result['profile'] ?? null) === 'CAdES-X-Long-Type-1' && ($result['timestamp_valid'] ?? null) !== true)
            || !in_array($result['profile'] ?? null, ['CAdES-BES', 'CAdES-X-Long-Type-1'], true)
            || ($result['payload_sha256'] ?? null) !== $digest
            || !is_string($result['certificate_thumbprint'] ?? null)
            || preg_match('/\A[0-9a-f]{64}\z/', $result['certificate_thumbprint']) !== 1) {
            throw new InvalidArgumentException('Qualified detached signature verification failed.');
        }

        return $result['certificate_thumbprint'];
    }
}
