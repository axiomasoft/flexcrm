<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Snapshot;

use FlexCrm\Modules\Entitlements\Application\Ports\CanonicalizerPort;
use InvalidArgumentException;
use stdClass;

final readonly class SignedSnapshot
{
    public function __construct(public string $payload, public string $signature) {}

    public function claims(): stdClass
    {
        return json_decode($this->payload, false, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  CanonicalizerPort|object  $jcs
     */
    public function envelope(object $jcs): string
    {
        $claims = $this->claims();
        $claims->signature_ed25519 = base64_encode(hex2bin($this->signature));
        $json = json_encode($claims, JSON_THROW_ON_ERROR);

        if ($jcs instanceof CanonicalizerPort) {
            return $jcs->canonicalize($json, zeroFloat: true);
        }

        $canonicalize = [$jcs, 'canonicalize'];
        if (!is_callable($canonicalize)) {
            throw new InvalidArgumentException('Canonicalizer must expose a canonicalize(string, bool) method.');
        }

        return (string) $canonicalize($json, true);
    }

    /** @return array{payload: string, key_id: string, signature: string, issued_at: string, expires_at: string, stale_until: string} */
    public function provisioningFields(): array
    {
        $claims = $this->claims();

        return [
            'payload' => $this->payload,
            'key_id' => $claims->key_id,
            'signature' => $this->signature,
            'issued_at' => $claims->issued_at,
            'expires_at' => $claims->expires_at,
            'stale_until' => $claims->read_stale_until,
        ];
    }
}
