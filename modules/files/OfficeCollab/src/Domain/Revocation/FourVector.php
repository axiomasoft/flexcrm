<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Revocation;

use InvalidArgumentException;

final readonly class FourVector
{
    public const int MAX_COUNTER = 9_007_199_254_740_991;

    public function __construct(public int $drive, public int $node, public int $subject, public int $global)
    {
        foreach ($this->toArray() as $counter) {
            if ($counter < 0 || $counter > self::MAX_COUNTER) {
                throw new InvalidArgumentException('Collaboration permission version is out of range.');
            }
        }
    }

    public static function fromClaim(mixed $claim): self
    {
        if (!is_array($claim) || count($claim) !== 4
            || !is_int($claim['drive'] ?? null) || !is_int($claim['node'] ?? null)
            || !is_int($claim['subject'] ?? null) || !is_int($claim['global'] ?? null)) {
            throw new InvalidArgumentException('A complete collaboration permission version is required.');
        }

        return new self($claim['drive'], $claim['node'], $claim['subject'], $claim['global']);
    }

    /** @return array{drive:int,node:int,subject:int,global:int} */
    public function toArray(): array
    {
        return ['drive' => $this->drive, 'node' => $this->node, 'subject' => $this->subject, 'global' => $this->global];
    }
}
