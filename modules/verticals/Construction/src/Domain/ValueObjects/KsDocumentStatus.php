<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\ValueObjects;

/**
 * Canonical lifecycle statuses for KS-2 acceptance acts (`cns_ks2_acts`).
 */
enum KsDocumentStatus: string
{
    case Draft = 'draft';
    case InApproval = 'in_approval';
    case SignedInternal = 'signed_internal';
    case EdoDispatched = 'edo_dispatched';
    case AcceptedFinal = 'accepted_final';
    case Superseded = 'superseded';
    case Voided = 'voided';

    #[\NoDiscard]
    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Draft => in_array($next, [self::InApproval, self::SignedInternal, self::AcceptedFinal, self::Voided], true),
            self::InApproval => in_array($next, [self::SignedInternal, self::AcceptedFinal, self::Draft, self::Voided], true),
            self::SignedInternal => in_array($next, [self::EdoDispatched, self::AcceptedFinal, self::Voided], true),
            self::EdoDispatched => in_array($next, [self::AcceptedFinal], true),
            self::AcceptedFinal => $next === self::Superseded,
            self::Superseded, self::Voided => false,
        };
    }

    #[\NoDiscard]
    public function isStatutoryImmutable(): bool
    {
        return $this === self::AcceptedFinal;
    }
}
