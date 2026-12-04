<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Domain\ValueObjects;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Monotonic Taint Lattice origin mark assigned to external egress / MCP payloads (`ADR-N32`, `E10.3`).
 */
enum ExternalTrustTaintMark: string
{
    case FirstPartyNative = 'first_party_native';
    case FirstPartySibling = 'first_party_sibling';
    case ExternalPartnerUntrusted = 'external_partner_untrusted';

    #[\NoDiscard]
    public static function fromTrustTier(string $trustTier): self
    {
        return match ($trustTier) {
            'first_party_native' => self::FirstPartyNative,
            'first_party_sibling' => self::FirstPartySibling,
            'verified_partner' => self::ExternalPartnerUntrusted,
            default => throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.unknown_external_trust_tier',
                detail: sprintf('Unsupported external trust_tier "%s".', $trustTier),
                context: ['trust_tier' => $trustTier],
            ),
        };
    }

    #[\NoDiscard]
    public function isUntrusted(): bool
    {
        return $this === self::ExternalPartnerUntrusted;
    }

    #[\NoDiscard]
    public function requiresAlwaysConfirmHitl(): bool
    {
        return $this === self::ExternalPartnerUntrusted;
    }
}
