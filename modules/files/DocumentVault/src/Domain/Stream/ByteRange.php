<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Stream;

use OutOfRangeException;

final readonly class ByteRange
{
    private function __construct(public int $start, public int $length, public bool $partial) {}

    public static function parse(?string $header, int $size): self
    {
        if ($header === null) {
            return new self(0, $size, false);
        }
        if ($size <= 0 || preg_match('/\Abytes=([0-9]{0,20})-([0-9]{0,20})\z/i', $header, $range) !== 1
            || ($range[1] === '' && ($range[2] === '' || (int) $range[2] === 0))) {
            throw new OutOfRangeException('The requested byte range cannot be served.');
        }
        if ($range[1] === '') {
            $length = min($size, (int) $range[2]);

            return new self($size - $length, $length, true);
        }
        $start = (int) $range[1];
        $end = $range[2] === '' ? $size - 1 : min($size - 1, (int) $range[2]);
        if ($start > $end) {
            throw new OutOfRangeException('The requested byte range cannot be served.');
        }

        return new self($start, 1 + $end - $start, true);
    }
}
