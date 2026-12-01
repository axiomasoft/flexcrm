<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Domain;

final class CatalogQuery
{
    /** @param list<string> $vocabulary */
    public static function project(string $input, array $vocabulary): string
    {
        $tokens = preg_split('/[^\p{L}]+/u', mb_strtolower($input), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $safe = array_intersect($tokens, $vocabulary);

        return implode(' ', array_slice(array_values(array_unique($safe)), 0, 24));
    }
}
