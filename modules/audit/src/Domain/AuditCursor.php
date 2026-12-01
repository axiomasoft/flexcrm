<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Domain;

use InvalidArgumentException;

final readonly class AuditCursor
{
    public function __construct(public string $txId = '0', public string $seq = '0')
    {
        if (!self::inRange($txId, '18446744073709551615') || !self::inRange($seq, '9223372036854775807')) {
            throw new InvalidArgumentException('Invalid audit transaction cursor.');
        }
    }

    private static function inRange(string $value, string $max): bool
    {
        return preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) === 1
            && (strlen($value) < strlen($max) || (strlen($value) === strlen($max) && strcmp($value, $max) <= 0));
    }

    public static function after(array $event): self
    {
        return new self($event['tx_id'], $event['seq']);
    }

    public function isAtOrBefore(self $other): bool
    {
        $txOrder = (strlen($this->txId) <=> strlen($other->txId)) ?: strcmp($this->txId, $other->txId);
        if ($txOrder !== 0) {
            return $txOrder < 0;
        }

        return ((strlen($this->seq) <=> strlen($other->seq)) ?: strcmp($this->seq, $other->seq)) <= 0;
    }
}
