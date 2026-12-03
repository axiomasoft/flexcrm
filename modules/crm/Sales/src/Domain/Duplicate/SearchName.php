<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Duplicate;

final class SearchName
{
    public static function normalize(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)), 'UTF-8');
    }
}
