<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Exchange;

use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;

final class CsvFormulaInjectionDefense
{
    public static function neutralize(string $value): string
    {
        $dangerous = preg_match('/\A[\p{Z}\s]*[=+@\-\t\r\n\x00|＝＋－＠]/u', $value);
        if ($dangerous === false) {
            throw SpreadsheetsProblems::fromCode('runtime_failed', 503);
        }

        return $dangerous === 1 ? "'".$value : $value;
    }
}
