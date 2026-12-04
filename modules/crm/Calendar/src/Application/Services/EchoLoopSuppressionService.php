<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;

/**
 * Suppresses CalDAV and Outbox echo loops using `(ical_sequence, origin_mutation_hash)`
 * plus optional RFC 9110 quoted ETag comparison.
 */
final readonly class EchoLoopSuppressionService
{
    public function __construct(
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * Computes deterministic RFC 8785 JCS SHA-256 mutation hash (`jcs-sha256-v1:<64hex>`).
     *
     * @param array<string, mixed> $payload
     */
    #[\NoDiscard]
    public function computeMutationHash(array $payload): string
    {
        $canonical = $this->canonicalizer->canonicalizeValue($payload);

        return 'jcs-sha256-v1:'.JcsDigest::ofCanonical($canonical)->value;
    }

    /**
     * Returns true when an incoming CalDAV/webhook mutation is an echo of an already-applied
     * local mutation (same `origin_mutation_hash` and non-advancing `ical_sequence`, or matching ETag).
     */
    #[\NoDiscard]
    public function isEcho(
        int $incomingIcalSequence,
        ?string $incomingOriginMutationHash,
        int $storedIcalSequence,
        ?string $storedOriginMutationHash,
        ?string $incomingEtag = null,
        ?string $lastPushedEtag = null,
    ): bool {
        if ($incomingEtag !== null && $lastPushedEtag !== null && hash_equals($lastPushedEtag, $incomingEtag)) {
            return true;
        }

        if ($incomingOriginMutationHash === null || $incomingOriginMutationHash === '' || $storedOriginMutationHash === null || $storedOriginMutationHash === '') {
            return false;
        }

        return hash_equals($storedOriginMutationHash, $incomingOriginMutationHash)
            && $incomingIcalSequence <= $storedIcalSequence;
    }
}
