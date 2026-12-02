<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Domain;

use UnexpectedValueException;

final class AuditSignedHead
{
    private const array FIELDS = [
        'account_id', 'partition_name', 'tx_id_min', 'tx_id_max', 'seq_min', 'seq_max',
        'leaf_count', 'merkle_root', 'prev_chain_hash', 'chain_hash',
    ];

    public static function payload(AuditCanonicalRow $canonical, array $head): string
    {
        return $canonical->encode(['type' => 'flexcrm.audit.signed_tree_head.v1'] + array_intersect_key($head, array_flip(self::FIELDS)));
    }

    public static function digest(string $hex): string
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $hex) !== 1) {
            throw new UnexpectedValueException('Invalid audit digest.');
        }

        return sodium_hex2bin($hex);
    }
}
