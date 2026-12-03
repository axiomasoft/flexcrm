<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Contracts;

enum FieldPolicyMode: string
{
    case Hidden = 'hidden';
    case Masked = 'masked';
    case ReadOnly = 'read_only';
    case ReadWrite = 'read_write';

    public function rank(): int
    {
        return match ($this) {
            self::Hidden => 0,
            self::Masked => 1,
            self::ReadOnly => 2,
            self::ReadWrite => 3,
        };
    }

    public function covers(self $requested): bool
    {
        return $this->rank() >= $requested->rank();
    }
}
