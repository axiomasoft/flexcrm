<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Exchange;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Spreadsheets\Domain\Exchange\CsvFormulaInjectionDefense;
use Vaulter\Sheets\Data\WorkbookProblem;

final class GuardCsvExport
{
    public function sanitize(string $input, string $delimiter, string $quote, string $lineEnding): string
    {
        if (!in_array($delimiter, [',', ';', "\t", '|', ':'], true) || !in_array($quote, ['"', "'"], true)
            || !in_array($lineEnding, ["\n", "\r\n"], true)) {
            throw new WorkbookProblem('unsupported_content', 422, ['reason' => 'unsupported_csv_dialect']);
        }
        $hasBom = str_starts_with($input, "\xef\xbb\xbf");
        $offset = $hasBom ? 3 : 0;
        $output = $hasBom ? "\xef\xbb\xbf" : '';
        $length = strlen($input);
        $separators = $delimiter."\r\n";

        while ($offset < $length) {
            $start = $offset;
            $quoted = $input[$offset] === $quote;
            if ($quoted) {
                $end = self::closingQuote($input, $offset + 1, $quote);
                $value = str_replace($quote.$quote, $quote, substr($input, $offset + 1, $end - $offset - 1));
                $offset = $end + 1;
            } else {
                $width = strcspn($input, $separators, $offset);
                $value = substr($input, $offset, $width);
                $offset += $width;
            }

            // The runtime quotes numeric-looking strings and emits JS numbers as bare scalars.
            $number = !$quoted && preg_match('/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:e[+-]?[0-9]+)?\z/', $value) === 1;
            try {
                $safe = $number ? $value : CsvFormulaInjectionDefense::neutralize($value);
            } catch (DomainProblem $problem) {
                throw new WorkbookProblem($problem->legacyV1Code() ?? $problem->errorCode, $problem->httpStatus(), $problem->context);
            }
            $output .= $safe === $value
                ? substr($input, $start, $offset - $start)
                : $quote.str_replace($quote, $quote.$quote, $safe).$quote;

            if ($offset === $length) {
                break;
            }
            if ($input[$offset] === $delimiter) {
                $output .= $delimiter;
                ++$offset;
            } elseif (substr_compare($input, $lineEnding, $offset, strlen($lineEnding)) === 0) {
                $output .= $lineEnding;
                $offset += strlen($lineEnding);
            } else {
                throw new WorkbookProblem('runtime_failed', 503);
            }
        }

        return $output;
    }

    private static function closingQuote(string $input, int $offset, string $quote): int
    {
        while (($end = strpos($input, $quote, $offset)) !== false) {
            if (($input[$end + 1] ?? null) !== $quote) {
                return $end;
            }
            $offset = $end + 2;
        }

        throw new WorkbookProblem('runtime_failed', 503);
    }
}
