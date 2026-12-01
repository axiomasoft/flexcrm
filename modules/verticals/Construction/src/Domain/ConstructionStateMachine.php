<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain;

final class ConstructionStateMachine
{
    private const TRANSITIONS = [
        'draft' => ['in_review', 'cancelled'],
        'in_review' => ['draft', 'pending_sign', 'rejected', 'cancelled'],
        'pending_sign' => ['in_review', 'signed_locked', 'rejected', 'cancelled'],
        'signed_locked' => ['sent_edo'],
        'sent_edo' => ['counterparty_signed', 'rejected'],
    ];

    public static function allows(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }
}
