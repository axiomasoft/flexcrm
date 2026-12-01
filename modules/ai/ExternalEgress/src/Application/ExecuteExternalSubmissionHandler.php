<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Application;

use FlexChassis\Wire\Server\WireCall;
use FlexCrm\Modules\ExternalEgress\Contracts\GovernedEgressPort;
use FlexCrm\Modules\ExternalEgress\Contracts\UkepSignatureVerifierPort;
use InvalidArgumentException;

final readonly class ExecuteExternalSubmissionHandler
{
    public function __construct(private GovernedEgressPort $egress, private UkepSignatureVerifierPort $verifier) {}

    public function verify(array $input): array
    {
        [$payload, $signature, $digest] = $this->package($input);
        return ['signature_cert_thumbprint' => $this->verifier->verify($payload, $signature, $digest)];
    }

    public function execute(WireCall $call, array $input): array
    {
        $permit = $input['permit_id'] ?? null;
        if (!is_string($permit) || preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $permit) !== 1) {
            throw new InvalidArgumentException('A permit identifier is required.');
        }
        [$payload, $signature, $digest] = $this->package($input);
        $thumbprint = $this->verifier->verify($payload, $signature, $digest);
        return $this->egress->send($call, $permit, $payload, $signature, $thumbprint);
    }

    private function package(array $input): array
    {
        $digest = $input['payload_sha256'] ?? null;
        if (!is_string($digest) || preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1) {
            throw new InvalidArgumentException('An exact SHA-256 package digest is required.');
        }
        return [$this->decode($input['payload_base64'] ?? null), $this->decode($input['signature_base64'] ?? null), $digest];
    }

    private function decode(mixed $encoded): string
    {
        if (!is_string($encoded) || ($bytes = base64_decode($encoded, true)) === false
            || $bytes === '' || base64_encode($bytes) !== $encoded) {
            throw new InvalidArgumentException('Canonical base64 package bytes are required.');
        }
        return $bytes;
    }
}
