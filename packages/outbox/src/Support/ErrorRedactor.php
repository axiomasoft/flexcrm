<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Support;

use FlexChassis\Wire\WireError;
use PDOException;
use Throwable;

/**
 * Produces deterministic, PII- and secret-free diagnostic strings safe for persistence in
 * `deliveries.last_error_detail`, `carrier_intents.last_error_redacted`, and sweeper reports (Bug #19).
 */
final class ErrorRedactor
{
    public const int MAX_BYTES = 512;

    public static function redact(Throwable $error, int $maxBytes = self::MAX_BYTES): string
    {
        $shortClass = ($pos = strrpos($error::class, '\\')) !== false
            ? substr($error::class, $pos + 1)
            : $error::class;

        $meta = [$shortClass];
        if ($error instanceof WireError) {
            $meta[] = 'wire='.$error->errorCode;
            $meta[] = 'http='.$error->status;
        }
        if ($error instanceof PDOException) {
            $sqlState = is_string($error->errorInfo[0] ?? null) ? $error->errorInfo[0] : (string) $error->getCode();
            if (preg_match('/\A[0-9A-Z]{5}\z/', $sqlState) === 1) {
                $meta[] = 'sqlstate='.$sqlState;
            }
        } elseif ($error->getCode() !== 0 && $error->getCode() !== '') {
            $meta[] = 'code='.(string) $error->getCode();
        }

        // Strip Laravel QueryException SQL + bindings block entirely before regex scrubbing.
        $msg = $error->getMessage();
        $sqlMarker = stripos($msg, '(Connection:');
        if ($sqlMarker !== false) {
            $msg = substr($msg, 0, $sqlMarker);
        }
        $sqlMarker2 = stripos($msg, '(SQL:');
        if ($sqlMarker2 !== false) {
            $msg = substr($msg, 0, $sqlMarker2);
        }

        // Scrub credentials, tokens, URLs with auth/query, emails, phones, quoted literals, long hex/base64.
        $patterns = [
            '#(?:Bearer|Basic|Token)\s+[A-Za-z0-9._~+/=-]{8,}#i' => '[REDACTED_TOKEN]',
            '#\b(password|passwd|pwd|secret|token|api[_-]?key|signature|sig)\s*[:=]\s*(?:\'[^\']*\'|"[^"]*"|[^\s,;]+)#i' => '$1=[REDACTED]',
            '#([a-z][a-z0-9+.-]*://)[^\s/]+@#i' => '$1[REDACTED_CREDS]@',
            '#(\?[A-Za-z0-9._~%&+=-]+)#' => '?[REDACTED_QUERY]',
            '#[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}#' => '[REDACTED_EMAIL]',
            '#\+?[0-9][0-9\s().-]{7,18}[0-9]#' => '[REDACTED_NUM]',
            '#\'(?:[^\']|\'\'){1,512}\'#' => "'[REDACTED]'",
            '#\b[0-9a-f]{32,}\b#i' => '[REDACTED_HEX]',
            '#[\r\n\t]+#' => ' ',
        ];
        $scrubbed = preg_replace(array_keys($patterns), array_values($patterns), $msg) ?? '';
        $scrubbed = trim(preg_replace('/\s{2,}/', ' ', $scrubbed) ?? '');

        $prefix = '['.implode(' ', $meta).']';
        $full = $scrubbed !== '' ? $prefix.' '.$scrubbed : $prefix;
        $limit = max(32, $maxBytes);

        if (function_exists('mb_strcut')) {
            return mb_strcut($full, 0, $limit, 'UTF-8');
        }

        return self::truncateUtf8Bytes($full, $limit);
    }

    private static function truncateUtf8Bytes(string $value, int $maxBytes): string
    {
        if (strlen($value) <= $maxBytes) {
            return $value;
        }

        $slice = substr($value, 0, $maxBytes);
        // Back off trailing incomplete UTF-8 continuation bytes.
        $i = strlen($slice) - 1;
        while ($i >= 0 && (ord($slice[$i]) & 0xC0) === 0x80) {
            $i--;
        }
        if ($i >= 0) {
            $lead = ord($slice[$i]);
            $expectedLen = match (true) {
                ($lead & 0x80) === 0x00 => 1,
                ($lead & 0xE0) === 0xC0 => 2,
                ($lead & 0xF0) === 0xE0 => 3,
                ($lead & 0xF8) === 0xF0 => 4,
                default => 1,
            };
            if ($i + $expectedLen > strlen($slice)) {
                return substr($slice, 0, $i);
            }
        }

        return $slice;
    }
}
